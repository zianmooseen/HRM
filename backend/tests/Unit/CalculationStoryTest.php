<?php

namespace Tests\Unit;

use App\Services\Compliance\GratuityCalculator;
use App\Services\Leave\SickLeaveCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CalculationStoryTest extends TestCase
{
    #[DataProvider('sickTiers')]
    public function test_sick_tiers_reconcile_exact_days_pay_and_deductions(int $used, int $requested, array $tiers, float $gross, float $deduction): void
    {
        $rules = ['full_pay_days' => 15, 'half_pay_days' => 30, 'unpaid_days' => 45, 'calculation_basis' => 'fixture_daily_wage'];
        $result = (new SickLeaveCalculator)->calculate(['requested_days' => $requested, 'previously_used_days' => $used, 'daily_wage' => 300, 'has_medical_document' => true], $rules);
        $this->assertTrue($result['eligible']);
        $this->assertSame($rules, $result['rule_snapshot']);
        $actual = [];
        foreach ($result['items'] as $item) {
            $actual[$item['pay_tier']] = ($actual[$item['pay_tier']] ?? 0) + $item['days'];
            $this->assertSame('fixture_daily_wage', $item['calculation_basis']);
        }
        $this->assertEquals($tiers, $actual);
        $this->assertEquals($requested, array_sum(array_column($result['items'], 'days')));
        $this->assertEquals($gross, array_sum(array_column($result['items'], 'gross_pay_amount')));
        $this->assertEquals($deduction, array_sum(array_column($result['items'], 'deduction_amount')));
        $this->assertEquals($requested * 300, $gross + $deduction);
    }

    public static function sickTiers(): array
    {
        return [
            'SICK-001 first fifteen' => [0, 15, ['full_pay' => 15], 4500, 0],
            'SICK-002 mixed full half' => [10, 20, ['full_pay' => 5, 'half_pay' => 15], 3750, 2250],
            'SICK-003 thirty half' => [15, 30, ['half_pay' => 30], 4500, 4500],
            'SICK-004 forty five unpaid' => [45, 45, ['unpaid' => 45], 0, 13500],
            'SICK-006 used 14' => [14, 1, ['full_pay' => 1], 300, 0],
            'SICK-006 used 15' => [15, 1, ['half_pay' => 1], 150, 150],
            'SICK-006 used 44' => [44, 1, ['half_pay' => 1], 150, 150],
            'SICK-006 used 45' => [45, 1, ['unpaid' => 1], 0, 300],
            'SICK-006 used 89' => [89, 1, ['unpaid' => 1], 0, 300],
            'SICK-002 crosses all tiers' => [14, 35, ['full_pay' => 1, 'half_pay' => 30, 'unpaid' => 4], 4800, 5700],
        ];
    }

    #[DataProvider('gratuityCases')]
    public function test_gratuity_exact_service_boundaries_salary_basis_and_cap(int $days, float $expected): void
    {
        $start = CarbonImmutable::parse('2025-01-01');
        $rules = ['daily_wage_divisor' => 30, 'minimum_service_years' => 1, 'first_tier_years' => 5,
            'first_tier_days_per_year' => 21, 'second_tier_days_per_year' => 30, 'maximum_total_months' => 24];
        $result = (new GratuityCalculator)->calculate(['start_date' => $start->toDateString(), 'end_date' => $start->addDays($days - 1)->toDateString(), 'basic_salary' => 3000], $rules);
        $this->assertEquals($days, $result['service_days']);
        $this->assertEquals(100, $result['daily_wage']);
        $this->assertEqualsWithDelta($expected, $result['gratuity_amount'], 0.001);
        $this->assertSame($rules, $result['rule_snapshot']);
        $this->assertLessThanOrEqual(72000, $result['gratuity_amount']);
    }

    public static function gratuityCases(): array
    {
        return [
            'GRAT-001 364 days' => [364, 0], 'GRAT-002 365 days' => [365, 2100],
            'GRAT-002 366 days' => [366, 2105.75], 'GRAT-003 three exact service years' => [1095, 6300],
            'GRAT-004 five exact service years' => [1825, 10500], 'GRAT-004 six exact service years' => [2190, 13500],
            'GRAT-005 partial year' => [548, 3152.88], 'GRAT-007 cap' => [36500, 72000],
        ];
    }

    public function test_sick_medical_probation_and_generous_policy_are_explicit(): void
    {
        $calculator = new SickLeaveCalculator;
        $input = ['requested_days' => 5, 'daily_wage' => 300, 'is_in_probation' => true];
        $this->assertFalse($calculator->calculate($input, [])['eligible']);
        $unpaid = $calculator->calculate([...$input, 'has_medical_document' => true], []);
        $this->assertEquals(1500, $unpaid['items'][0]['deduction_amount']);
        $generous = $calculator->calculate([...$input, 'has_medical_document' => true], ['paid_sick_leave_during_probation' => true]);
        $this->assertEquals(0, $generous['items'][0]['deduction_amount']);
    }
}
