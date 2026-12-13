<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\StoryTestCase;

class PayrollRunSafetyTest extends StoryTestCase
{
    public function test_failed_mid_run_can_be_retried_without_partial_items_status_or_audit(): void
    {
        Employee::create(['company_id' => $this->company->id, 'employee_code' => 'SECOND', 'first_name' => 'Second', 'last_name' => 'Worker', 'display_name' => 'Second Worker', 'status' => 'active', 'basic_salary' => 5000]);
        $period = $this->period();
        $calculator = Mockery::mock(PayrollCalculator::class);
        $calculator->shouldReceive('calculateEmployee')->once()->ordered()->andReturn(['gross_pay' => 9000, 'net_pay' => 9000, 'total_deductions' => 0, 'snapshot' => [], 'items' => [['label' => 'Basic Salary', 'type' => 'earning', 'amount' => 9000]]]);
        $calculator->shouldReceive('calculateEmployee')->once()->ordered()->andThrow(ValidationException::withMessages(['payroll' => ['Controlled calculation failure.']]));
        $calculator->shouldReceive('calculateEmployee')->twice()->ordered()->passthru();
        $this->app->instance(PayrollCalculator::class, $calculator);
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertUnprocessable();
        $this->assertDatabaseCount('payslips', 0);
        $this->assertDatabaseCount('payslip_items', 0);
        $this->assertSame('draft', $period->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'payroll_period.run']);
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();
        $this->assertDatabaseCount('payslips', 2);
        $this->assertDatabaseCount('payslip_items', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payroll_period.run']);
    }

    public function test_audit_callback_failure_rolls_back_generated_payroll(): void
    {
        $period = $this->period();
        try {
            app(PayrollRunService::class)->run($period, function ($locked, $before) {
                AuditLog::create(['company_id' => $locked->company_id, 'action' => 'payroll_period.run', 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $locked->id]);
                throw new \RuntimeException('Controlled audit failure');
            });
            $this->fail('Expected controlled failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Controlled audit failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('payslips', 0);
        $this->assertDatabaseCount('payslip_items', 0);
        $this->assertSame('draft', $period->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'payroll_period.run']);
    }

    public function test_service_reloads_stale_period_and_rejects_approved_or_locked_generation(): void
    {
        $period = $this->period();
        PayrollPeriod::whereKey($period->id)->update(['status' => 'approved']);
        try {
            app(PayrollRunService::class)->run($period);
            $this->fail('Stale period was accepted');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('payslips', 0);
    }

    private function period(): PayrollPeriod
    {
        return PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);
    }
}
