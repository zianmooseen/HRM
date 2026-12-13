<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Illuminate\Support\Facades\Event;
use Tests\Support\StoryTestCase;

class LeaveTransitionRollbackTest extends StoryTestCase
{
    public function test_failure_after_sick_pay_and_balance_updates_rolls_back_the_entire_transition_and_allows_retry(): void
    {
        $type = LeaveType::where('code', 'sick_leave')->firstOrFail();
        $document = Document::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'document_type' => 'medical_certificate', 'title' => 'QA report', 'original_file_name' => 'qa.pdf',
            'disk' => 'local', 'path' => 'qa.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 20]);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['leave_type_id' => $type->id,
            'start_date' => '2026-11-20', 'end_date' => '2026-11-20', 'medical_certificate_document_id' => $document->id]))->assertCreated()->json('data.leave_request.id');
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, function (AuditLog $audit) {
            if ($audit->action === 'leave_request.approved') {
                throw new \RuntimeException('Controlled final audit failure');
            }
        });
        try {
            $this->postJson('/api/leave-requests/'.$id.'/approve')->assertStatus(500);
            $this->assertSame('pending', LeaveRequest::findOrFail($id)->status);
            $this->assertDatabaseCount('leave_pay_calculation_items', 0);
            $this->assertDatabaseMissing('leave_request_status_events', ['status' => 'approved']);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'leave_request.approved']);
            $balance = EmployeeLeaveBalance::firstOrFail();
            $this->assertSame('1.00', $balance->pending_days);
            $this->assertSame('0.00', $balance->used_days);
        } finally {
            Event::forget($event);
        }
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertOk();
        $this->assertDatabaseCount('leave_pay_calculation_items', 1);
        $this->assertSame('0.00', $balance->fresh()->pending_days);
        $this->assertSame('1.00', $balance->fresh()->used_days);
        $this->postJson('/api/leave-requests/'.$id.'/reject', ['rejection_reason' => 'Late rejection'])->assertUnprocessable();
        $this->assertSame(1, AuditLog::where('action', 'leave_request.approved')->count());
    }
}
