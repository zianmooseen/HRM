<?php

namespace Tests\Feature;

use App\Models\CompanyComplianceSetting;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Services\Payroll\EmployeePayView;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class RecurringPayrollProrationTest extends StoryTestCase
{
    #[DataProvider('prorationCases')]
    public function test_recurring_pay_item_is_prorated_to_its_effective_employment_window(
        string $policy,
        array $periodDates,
        array $assignmentDates,
        string $amount,
        ?string $expected,
        ?string $hireDate = null,
        ?string $lastWorkingDate = null,
    ): void {
        $this->configureDivisor($policy);
        if ($hireDate !== null) {
            $this->employee->update(['hire_date' => $hireDate]);
        }
        if ($lastWorkingDate !== null) {
            $this->employee->update(['status' => 'terminated']);
            $this->employee->terminations()->create([
                'company_id' => $this->company->id,
                'termination_date' => $lastWorkingDate,
                'last_working_date' => $lastWorkingDate,
                'basic_salary' => $this->employee->basic_salary,
                'status' => 'draft',
                'calculation_snapshot_json' => [],
            ]);
        }

        $this->assign('ALLOW', 'earning', $amount, ...$assignmentDates);
        $period = $this->createPeriod(...$periodDates);
        $slip = $this->runPayroll($period);
        $item = $slip->items()->where('label', 'ALLOW')->first();

        $this->assertSame($expected, $item?->amount);
    }

    public static function prorationCases(): array
    {
        // Independently calculated as decimal amounts multiplied by exact inclusive day ratios.
        return [
            'complete 28-day month pays the full assignment' => ['calendar_30', ['2026-02-01', '2026-02-28'], ['2026-02-01', '2026-02-28'], '3100.00', '3100.00'],
            'mid-month start pays 15 of 30 days' => ['calendar_30', ['2026-11-01', '2026-11-30'], ['2026-11-16', null], '3000.00', '1500.00'],
            'mid-month end pays 10 of 30 days' => ['calendar_30', ['2026-11-01', '2026-11-30'], ['2026-11-01', '2026-11-10'], '750.00', '250.00'],
            'actual-calendar 29 of 31 days' => ['actual_calendar_days', ['2026-12-01', '2026-12-31'], ['2026-12-02', '2026-12-30'], '99.00', '92.61'],
            'February leap day is counted' => ['actual_calendar_days', ['2028-02-01', '2028-02-29'], ['2028-02-16', '2028-02-29'], '100.00', '48.28'],
            'working days count 5 of 21 weekdays' => ['working_days', ['2026-11-01', '2026-11-30'], ['2026-11-07', '2026-11-13'], '52.50', '12.50'],
            'weekend-only assignment has no payable days' => ['working_days', ['2026-11-01', '2026-11-30'], ['2026-11-07', '2026-11-08'], '900.00', null],
            'multi-month combines 2/31, 1, and 15/31' => ['actual_calendar_days', ['2026-01-01', '2026-03-31'], ['2026-01-30', '2026-03-15'], '1234.56', '1911.58'],
            'hire and termination narrow the effective window to 6 of 31 days' => ['actual_calendar_days', ['2026-12-01', '2026-12-31'], ['2026-12-01', '2026-12-15'], '999.99', '193.55', '2026-12-10', '2026-12-20'],
            'assignment and period overlap but employment does not' => ['calendar_30', ['2026-11-01', '2026-11-30'], ['2026-11-01', '2026-11-10'], '900.00', null, '2026-11-11'],
            'zero-value component retains a zero-valued pay item' => ['calendar_30', ['2026-11-01', '2026-11-30'], ['2026-11-16', null], '0.00', '0.00'],
            'half cent rounds once after combining months' => ['calendar_30', ['2026-11-01', '2026-12-31'], ['2026-11-26', '2026-12-10'], '0.01', '0.01'],
        ];
    }

    public function test_prorated_earnings_and_deductions_reconcile_with_payslip_and_wps_net_amount(): void
    {
        $this->company->update([
            'mohre_establishment_number' => 'QA-MOHRE-1',
            'wps_bank_name' => 'Demo Bank',
            'wps_agent_code' => 'AGENT01',
            'wps_file_sender_id' => 'SENDER01',
        ]);
        $this->employee->update([
            'work_permit_number' => 'QA-WP-1',
            'bank_iban' => 'AE070331234567890123456',
            'bank_routing_code' => 'DEMOAEAD',
            'wps_person_id' => 'QA-WPS-1',
        ]);
        $this->assign('ALLOW', 'earning', '3000.00', '2026-11-16');
        $this->assign('DEDUCT', 'deduction', '750.00', '2026-11-21', '2026-11-30');
        $this->assign('BONUS', 'earning', '100.05', '2026-11-25', recurring: false);
        $leaveType = LeaveType::query()->where('code', 'unpaid_leave')->firstOrFail();
        LeaveRequest::create([
            ...$this->leavePayload(), 'company_id' => $this->company->id, 'leave_type_id' => $leaveType->id,
            'start_date' => '2026-11-20', 'end_date' => '2026-11-21', 'total_days' => 2, 'working_days' => 2,
            'status' => 'approved', 'requested_by' => $this->actor->id,
        ]);

        $period = $this->createPeriod('2026-11-01', '2026-11-30');
        $slip = $this->runPayroll($period);
        $this->assertSame('10600.05', $slip->gross_pay);
        $this->assertSame('850.00', $slip->total_deductions);
        $this->assertSame('9750.05', $slip->net_pay);
        $this->assertSame([
            'ALLOW' => '1500.00', 'BONUS' => '100.05', 'Basic Salary' => '9000.00',
            'DEDUCT' => '250.00', 'Unpaid leave deduction' => '600.00',
        ], $slip->items()->pluck('amount', 'label')->sortKeys(SORT_STRING)->all());

        $this->getJson('/api/payroll-periods/'.$period->id)->assertOk()
            ->assertJsonPath('data.payslips.0.net_pay', '9750.05');
        $this->postJson('/api/payroll-periods/'.$period->id.'/approve')->assertOk();
        $this->postJson('/api/payroll-periods/'.$period->id.'/wps-export')->assertCreated()
            ->assertJsonPath('data.wps_payroll_batch.total_amount', '9750.05');
        $this->assertDatabaseHas('wps_payroll_batch_items', ['payslip_id' => $slip->id, 'net_pay' => '9750.05']);

        $this->travelTo(now()->setDate(2026, 12, 1));
        $summary = app(EmployeePayView::class)->overview($this->employee, 2026)['ytd'];
        $this->assertSame(1, $summary['statements']);
        $this->assertSame('10600.05', $summary['gross_pay']);
        $this->assertSame('850.00', $summary['total_deductions']);
        $this->assertSame('9750.05', $summary['net_pay']);
    }

    public function test_each_dated_assignment_replacement_earns_its_own_prorated_amount(): void
    {
        $this->assign('ALLOW', 'earning', '2000.00', '2026-11-01', '2026-11-15');
        $assignment = $this->employee->salaryComponents()->firstOrFail();
        $this->employee->salaryComponents()->create([
            'company_id' => $this->company->id, 'salary_component_id' => $assignment->salary_component_id,
            'amount' => '3000.00', 'effective_from' => '2026-11-16', 'status' => 'active',
        ]);

        $slip = $this->runPayroll($this->createPeriod('2026-11-01', '2026-11-30'));

        $this->assertSame('11500.00', $slip->gross_pay);
        $this->assertSame(['1000.00', '1500.00'], $slip->items()->where('label', 'ALLOW')->orderBy('amount')->pluck('amount')->all());
    }

    private function configureDivisor(string $policy): void
    {
        CompanyComplianceSetting::create([
            'company_id' => $this->company->id, 'legal_rule_set_id' => DB::table('legal_rule_sets')->value('id'),
            'payroll_day_divisor' => $policy, 'annual_leave_accrual_method' => 'monthly', 'sick_leave_notification_days' => 3,
        ]);
    }

    private function assign(string $code, string $type, string $amount, string $from, ?string $to = null, bool $recurring = true): void
    {
        $component = $this->company->salaryComponents()->create([
            'code' => $code, 'name' => $code, 'type' => $type, 'is_recurring' => $recurring, 'status' => 'active',
        ]);
        $this->employee->salaryComponents()->create([
            'company_id' => $this->company->id, 'salary_component_id' => $component->id, 'amount' => $amount,
            'effective_from' => $from, 'effective_to' => $to, 'status' => 'active',
        ]);
    }

    private function createPeriod(string $start, string $end): PayrollPeriod
    {
        return PayrollPeriod::create([
            'company_id' => $this->company->id, 'period_start' => $start, 'period_end' => $end, 'pay_date' => $end, 'status' => 'draft',
        ]);
    }

    private function runPayroll(PayrollPeriod $period): Payslip
    {
        $this->postJson('/api/payroll-periods/'.$period->id.'/run')->assertOk();

        return $period->payslips()->where('employee_id', $this->employee->id)->firstOrFail();
    }
}
