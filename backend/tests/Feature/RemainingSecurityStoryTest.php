<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StoryTestCase;

class RemainingSecurityStoryTest extends StoryTestCase
{
    public function test_duplicate_branch_code_is_rejected_without_overwriting_existing_branch(): void
    {
        $this->postJson('/api/branches', ['name' => 'Overwrite attempt', 'code' => 'DXB', 'status' => 'active'])->assertUnprocessable();
        $this->assertSame('Dubai', $this->branch->fresh()->name);
        $this->assertDatabaseCount('branches', 1);
    }

    public function test_employee_salary_updates_require_salary_authority_not_just_profile_edit(): void
    {
        $this->signIn('hr_manager');
        $response = $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['version' => $this->employee->fresh()->version, 'employee_code' => 'FIXTURE', 'status' => 'active', 'basic_salary' => 1]));
        $this->assertContains($response->status(), [403, 422], 'Profile-edit permission must not authorize salary changes');
        $this->assertEquals(9000, $this->employee->fresh()->basic_salary);
    }

    public function test_employee_cannot_manage_balances_or_run_accrual(): void
    {
        $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $this->actor->id]);
        $type = LeaveType::where('code', 'annual_leave')->firstOrFail();
        $this->postJson('/api/leave-balances', ['employee_id' => $this->employee->id, 'leave_type_id' => $type->id, 'leave_year' => 2026,
            'opening_balance' => 0, 'accrued_days' => 999, 'carried_forward_days' => 0, 'adjusted_days' => 0])->assertForbidden();
        $this->postJson('/api/leave-balances/accrue-annual', ['leave_year' => 2026, 'accrual_date' => '2026-11-14'])->assertForbidden();
        $this->assertDatabaseCount('employee_leave_balances', 0);
    }

    public function test_cross_company_leave_type_is_rejected_without_pending_balance(): void
    {
        $other = Company::create(['name' => 'Foreign']);
        $type = LeaveType::create(['company_id' => $other->id, 'name' => 'Foreign leave', 'code' => 'foreign_leave', 'category' => 'custom', 'paid_type' => 'paid', 'status' => 'active']);
        $this->postJson('/api/leave-requests', $this->leavePayload(['leave_type_id' => $type->id]))->assertUnprocessable();
        $this->assertDatabaseCount('leave_requests', 0);
        $this->assertDatabaseCount('employee_leave_balances', 0);
    }

    public function test_employee_document_upload_is_own_only_and_government_profile_is_forbidden(): void
    {
        Storage::fake('local');
        $this->signIn('employee', 'self');
        $own = Employee::create(['company_id' => $this->company->id, 'employee_code' => 'OWN', 'user_id' => $this->actor->id,
            'first_name' => 'Self', 'last_name' => 'Fixture', 'display_name' => 'Self Fixture', 'status' => 'active']);
        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id, 'document_type' => 'contract',
            'file' => UploadedFile::fake()->create('foreign.pdf', 10, 'application/pdf')])->assertForbidden();
        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $own->id, 'document_type' => 'contract',
            'file' => UploadedFile::fake()->create('own.pdf', 10, 'application/pdf')])->assertCreated();
        $this->getJson('/api/employees/'.$own->id.'/government-profile')->assertForbidden();
        $this->assertDatabaseCount('documents', 1);
    }

    public function test_approved_correction_cannot_be_decided_again_or_create_duplicate_attendance(): void
    {
        $id = $this->postJson('/api/attendance-correction-requests', ['employee_id' => $this->employee->id,
            'date' => '2026-11-10', 'correction_type' => 'missed_check_in', 'requested_check_in' => '09:00',
            'requested_check_out' => '18:00', 'requested_status' => 'present', 'reason' => 'Synthetic missed punch'])->assertCreated()->json('data.attendance_correction_request.id');
        $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertOk();
        $before = AttendanceRecord::firstOrFail()->getRawOriginal();
        $this->postJson('/api/attendance-correction-requests/'.$id.'/approve')->assertUnprocessable();
        $this->postJson('/api/attendance-correction-requests/'.$id.'/reject', ['rejection_reason' => 'Invalid second decision'])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertSame($before, AttendanceRecord::firstOrFail()->getRawOriginal());
    }

    public function test_audit_history_has_no_public_update_or_delete_action(): void
    {
        $id = $this->postJson('/api/employees', $this->employeePayload())->assertCreated()->json('data.employee.id');
        $log = AuditLog::where('auditable_id', $id)->where('action', 'employee.created')->firstOrFail();
        $before = $log->getRawOriginal();
        $this->putJson('/api/audit-logs/'.$log->id, ['action' => 'forged'])->assertStatus(405);
        $this->deleteJson('/api/audit-logs/'.$log->id)->assertStatus(405);
        $this->assertSame($before, $log->fresh()->getRawOriginal());
    }
}
