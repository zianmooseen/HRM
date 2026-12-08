<?php

namespace Tests\Feature;

use App\Models\CompanyComplianceSetting;
use App\Models\Document;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Services\Compliance\EmiratisationComplianceService;
use App\Services\Compliance\GratuityCalculator;
use App\Services\Leave\AnnualLeaveAccrualService;
use App\Services\Leave\SickLeaveCalculator;
use App\Services\Leave\SickLeavePayService;
use App\Services\Payroll\PayrollCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

/** Independent QA oracles: retain application failures rather than changing expectations. */
class QaIndependentCalculationTest extends StoryTestCase
{
    private static function cases(string $type): array
    {
        $fixtures = json_decode(file_get_contents(__DIR__.'/../../../qa/fixtures/calculations.json'), true, flags: JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($fixtures[$type] as $row) {
            $cases[$row['id']] = [$row];
        }

        return $cases;
    }

    public static function sickCases(): array
    {
        return self::cases('sick');
    }

    public static function gratuityCases(): array
    {
        return self::cases('gratuity');
    }

    public static function payrollCases(): array
    {
        return self::cases('payroll');
    }

    #[DataProvider('sickCases')]
    public function test_independent_sick_leave_money(array $row): void
    {
        $result = app(SickLeaveCalculator::class)->calculate([
            'requested_days' => $row['days'], 'previously_used_days' => $row['used'],
            'daily_wage' => $row['daily'], 'has_medical_document' => true,
        ], ['full_pay_days' => 15, 'half_pay_days' => 30, 'unpaid_days' => 45]);
        $this->assertTrue($result['eligible']);
        $this->assertSame($row['gross'], number_format(array_sum(array_column($result['items'], 'gross_pay_amount')), 2, '.', ''));
        $this->assertSame($row['deduction'], number_format(array_sum(array_column($result['items'], 'deduction_amount')), 2, '.', ''));
    }

    #[DataProvider('gratuityCases')]
    public function test_independent_gratuity_money(array $row): void
    {
        $start = CarbonImmutable::parse('2025-01-01');
        $result = app(GratuityCalculator::class)->calculate([
            'start_date' => $start->toDateString(), 'end_date' => $start->addDays($row['days'] - 1)->toDateString(), 'basic_salary' => '3000.00',
        ], []);
        $this->assertSame($row['amount'], number_format($result['gratuity_amount'], 2, '.', ''));
    }

    #[DataProvider('payrollCases')]
    public function test_independent_calendar_30_payroll(array $row): void
    {
        // Fixture policy: April has 30 days, 9000/30 = 300 per employed day.
        CompanyComplianceSetting::create(['company_id' => $this->company->id,
            'legal_rule_set_id' => DB::table('legal_rule_sets')->value('id'),
            'payroll_day_divisor' => 'calendar_30', 'annual_leave_accrual_method' => 'monthly',
            'sick_leave_notification_days' => 3]);
        $this->employee->update(['hire_date' => $row['hire'], 'basic_salary' => '9000.00']);
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => $row['start'], 'period_end' => $row['end'], 'pay_date' => '2026-05-01', 'status' => 'draft']);
        $result = app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $period);
        $this->assertSame($row['expected'], number_format($result['net_pay'], 2, '.', ''), 'Independent calendar_30 employment-window fixture differs.');
    }

    public function test_po_l_003_annual_leave_after_one_year(): void
    {
        $this->employee->update(['hire_date' => '2025-01-01']);
        $actual = app(AnnualLeaveAccrualService::class)->entitlementDays($this->employee->fresh(), CarbonImmutable::parse('2026-01-02', 'Asia/Dubai'));
        $this->assertSame(30.0, $actual);
    }

    public function test_em_i_013_2026_year_end_target_is_ten_percent_not_two_percent(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Asia/Dubai'));
        $rule = (array) DB::table('emiratisation_rules')->where('category', 'large_50_plus')->first();
        $result = app(EmiratisationComplianceService::class)->calculate(
            ['emiratisation_applicable' => true, 'emiratisation_category' => 'large_50_plus'],
            ['total_active_workers' => 100, 'total_skilled_workers' => 100, 'total_skilled_uae_citizens' => 2], $rule);
        // MoHRE cumulative year-end 2026 target is 10%; fixture has no exemption.
        $this->assertSame(10, $result['required_uae_citizens'], '2026 default calculation understates cumulative skilled-worker target.');
        $this->assertSame(8, $result['missing_uae_citizens']);
    }

    public function test_q_a_cal_c_003_2026_contribution_rate_is_current(): void
    {
        $amount = DB::table('emiratisation_rules')->where('category', 'large_50_plus')->value('contribution_amount_per_missing_citizen');
        $this->assertSame('120000.00', number_format((float) $amount, 2, '.', ''), '2026: AED 10000 monthly x 12; annual contribution fixture.');
    }

    public function test_leave_overlap_is_rejected_without_another_balance_reservation(): void
    {
        $payload = $this->leavePayload();
        $this->postJson('/api/leave-requests', $payload)->assertCreated();
        $this->postJson('/api/leave-requests', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('leave_requests', 1);
    }

    public function test_sick_pay_uses_guaranteed_full_wage_for_half_pay_deduction(): void
    {
        // Guaranteed wage fixture: AED 9000 basic + AED 3000 fixed allowance.
        $this->employee->update(['basic_salary' => '9000.00', 'monthly_salary' => '12000.00']);
        $type = LeaveType::where('code', 'sick_leave')->firstOrFail();
        $document = Document::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'document_type' => 'medical_certificate', 'title' => 'Synthetic medical report',
            'original_file_name' => 'qa.pdf', 'disk' => 'local', 'path' => 'qa.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 20]);
        LeaveRequest::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => $type->id, 'start_date' => '2026-01-01', 'end_date' => '2026-01-15',
            'total_days' => 15, 'working_days' => 15, 'status' => 'approved', 'requested_by' => $this->actor->id]);
        $request = LeaveRequest::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'leave_type_id' => $type->id, 'start_date' => '2026-02-02', 'end_date' => '2026-02-02',
            'total_days' => 1, 'working_days' => 1, 'status' => 'pending', 'medical_certificate_document_id' => $document->id, 'requested_by' => $this->actor->id]);
        $result = app(SickLeavePayService::class)->calculate($request);
        $this->assertSame('200.00', number_format(array_sum(array_column($result['items'], 'deduction_amount')), 2, '.', ''),
            'Guaranteed wage 12000 / 30 x 50% = AED 200; basic-only wage is insufficient.');
    }
}
