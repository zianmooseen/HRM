<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class CorrectionTransitionRollbackTest extends StoryTestCase
{
    public static function failures(): array
    {
        return ['after update' => [false, 'attendance.updated'], 'after creation' => [true, 'attendance.created'],
            'after decision' => [false, 'attendance_correction.approved'], 'after missing decision' => [true, 'attendance_correction.approved']];
    }

    #[DataProvider('failures')]
    public function test_failed_approval_restores_attendance_status_and_audits_then_can_retry(bool $missing, string $action): void
    {
        if (! $missing) {
            $this->record();
        }
        $id = $this->submit();
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, function (AuditLog $audit) use ($action) {
            if ($audit->action === $action) {
                throw new \RuntimeException('Controlled correction failure');
            }
        });
        try {
            $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertStatus(500);
            $this->assertSame('pending', AttendanceCorrectionRequest::findOrFail($id)->status);
            $this->assertDatabaseCount('attendance_records', $missing ? 0 : 1);
            if (! $missing) {
                $this->assertStringStartsWith('09:00', AttendanceRecord::firstOrFail()->check_in);
            }
            $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance_correction.approved']);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance.updated']);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance.created']);
        } finally {
            Event::forget($event);
        }
        $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertOk();
        $this->postJson('/api/attendance-correction-requests/'.$id.'/reject', ['rejection_reason' => 'Late rejection'])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertSame(1, AuditLog::where('action', 'attendance_correction.approved')->count());
    }

    public function test_approval_revalidates_linked_attendance_date_and_employee(): void
    {
        $record = $this->record();
        $id = $this->submit();
        $record->update(['date' => '2026-11-11']);
        $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertUnprocessable();
        $this->assertSame('pending', AttendanceCorrectionRequest::findOrFail($id)->status);
        $this->assertStringStartsWith('09:00', $record->fresh()->check_in);
    }

    public function test_department_branch_and_foreign_company_decisions_are_denied(): void
    {
        Role::where('slug', 'department_manager')->firstOrFail()->permissions()->syncWithoutDetaching(Permission::where('slug', 'attendance.approve')->value('id'));
        $id = $this->submit();
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']);
        $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']);
        foreach ([['department', ['department_id' => $department->id]], ['branch', ['branch_id' => $branch->id]]] as [$scope, $extra]) {
            $this->signIn('department_manager', $scope, $extra);
            $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertNotFound();
            $this->postJson('/api/attendance-correction-requests/'.$id.'/reject', ['rejection_reason' => 'Outside scope'])->assertNotFound();
        }
        $this->signIn('company_admin');
        $other = Company::create(['name' => 'Foreign']);
        $employee = Employee::create(['company_id' => $other->id, 'employee_code' => 'FOREIGN', 'first_name' => 'Foreign', 'last_name' => 'Worker', 'display_name' => 'Foreign Worker', 'status' => 'active']);
        $foreign = AttendanceCorrectionRequest::create(['company_id' => $other->id, 'employee_id' => $employee->id, 'date' => '2026-11-10', 'correction_type' => 'wrong_time', 'requested_status' => 'present', 'reason' => 'QA', 'status' => 'pending']);
        $this->postJson('/api/attendance-correction-requests/'.$foreign->id.'/approve')->assertNotFound();
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance_correction.approved']);
    }

    public function test_soft_deleted_logical_entry_returns_a_business_error_without_duplicate_or_resurrection(): void
    {
        $record = $this->record();
        $record->delete();
        $id = $this->submit();
        $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertUnprocessable();
        $this->assertSame('pending', AttendanceCorrectionRequest::findOrFail($id)->status);
        $this->assertSame(0, AttendanceRecord::count());
        $this->assertSame(1, AttendanceRecord::withTrashed()->count());
    }

    public function test_employee_filter_reads_the_selected_employees_correction(): void
    {
        $this->submit();
        $other = Employee::create(['company_id' => $this->company->id, 'employee_code' => 'SECOND', 'first_name' => 'Second', 'last_name' => 'Worker', 'display_name' => 'Second Worker', 'status' => 'active']);
        $id = $this->postJson('/api/attendance-correction-requests', ['employee_id' => $other->id, 'date' => '2026-11-10', 'correction_type' => 'wrong_time', 'requested_status' => 'present', 'reason' => 'QA'])->assertCreated()->json('data.attendance_correction_request.id');
        $this->getJson('/api/attendance-correction-requests?employee_id='.$other->id)->assertOk()
            ->assertJsonCount(1, 'data.attendance_correction_requests')->assertJsonPath('data.attendance_correction_requests.0.id', $id);
    }

    private function record(): AttendanceRecord
    {
        return AttendanceRecord::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'date' => '2026-11-10', 'check_in' => '09:00', 'status' => 'present', 'source' => 'manual']);
    }

    private function submit(): int
    {
        return $this->postJson('/api/attendance-correction-requests', ['employee_id' => $this->employee->id, 'date' => '2026-11-10',
            'correction_type' => 'wrong_time', 'requested_status' => 'present', 'requested_check_in' => '08:00', 'reason' => 'QA correction'])->assertCreated()->json('data.attendance_correction_request.id');
    }
}
