<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EmployeeTermination;
use App\Models\PayrollPeriod;
use Illuminate\Support\Facades\Event;
use Tests\Support\StoryTestCase;

class PayrollSettlementBalanceTest extends StoryTestCase
{
    public function test_payroll_only_pays_the_outstanding_final_settlement(): void
    {
        [$termination, $period] = $this->fixture();
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->assertSame('600.00', $period->payslips()->firstOrFail()->net_pay);
        $this->postJson('/api/payroll-periods/'.$period->id.'/approve')->assertOk();
        $this->assertSame('1000.00', $termination->fresh()->paid_amount);
        $this->assertSame('paid', $termination->fresh()->status);
    }

    public function test_a_manual_payment_after_generation_requires_regenerating_the_draft(): void
    {
        [$termination, $period] = $this->fixture();
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->postJson('/api/employee-terminations/'.$termination->id.'/mark-paid', ['paid_amount' => 700])->assertOk();
        $this->postJson('/api/payroll-periods/'.$period->id.'/approve')->assertConflict();
        $this->assertSame('processed', $period->fresh()->status);
        $this->assertSame('draft', $period->payslips()->firstOrFail()->status);
        $this->assertSame('700.00', $termination->fresh()->paid_amount);
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->assertSame('300.00', $period->payslips()->firstOrFail()->net_pay);
    }

    public function test_failed_manual_payment_audit_rolls_back_the_payment(): void
    {
        [$termination] = $this->fixture();
        $event = 'eloquent.creating: '.AuditLog::class;
        Event::listen($event, fn () => throw new \RuntimeException('Synthetic audit failure'));
        try {
            $this->postJson('/api/employee-terminations/'.$termination->id.'/mark-paid', ['paid_amount' => 700])->assertInternalServerError();
        } finally {
            Event::forget($event);
        }
        $this->assertSame('400.00', $termination->fresh()->paid_amount);
    }

    private function fixture(): array
    {
        $this->employee->update(['status' => 'terminated', 'basic_salary' => 0]);
        $termination = $this->employee->terminations()->create(['company_id' => $this->company->id, 'termination_date' => '2026-11-10',
            'last_working_date' => '2026-11-10', 'basic_salary' => 0, 'other_earnings_amount' => 1000,
            'final_settlement_amount' => 1000, 'paid_amount' => 400, 'status' => 'partially_paid', 'calculation_snapshot_json' => []]);
        $period = $this->company->payrollPeriods()->create(['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);

        return [$termination, $period];
    }
}
