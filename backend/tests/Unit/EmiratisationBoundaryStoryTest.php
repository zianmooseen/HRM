<?php

namespace Tests\Unit;

use App\Services\Compliance\EmiratisationComplianceService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmiratisationBoundaryStoryTest extends TestCase
{
    #[DataProvider('headcounts')]
    public function test_effective_fixture_headcount_limits_and_contribution(int $workers, int $skilled, int $citizens, int $required, string $status): void
    {
        $rule = ['min_employee_count' => 50, 'annual_growth_percent' => 2, 'contribution_amount_per_missing_citizen' => 6000];
        $result = (new EmiratisationComplianceService)->calculate(['emiratisation_applicable' => true, 'emiratisation_category' => 'large_50_plus'],
            ['total_active_workers' => $workers, 'total_skilled_workers' => $skilled, 'total_skilled_uae_citizens' => $citizens], $rule);
        $this->assertSame($required, $result['required_uae_citizens']);
        $this->assertSame($status, $result['compliance_status']);
        $this->assertEquals(max(0, $required - $citizens) * 6000, $result['estimated_contribution_amount']);
        $this->assertSame($rule, $result['rule_snapshot_json']);
    }

    public static function headcounts(): array
    {
        return ['EMIR-003 49 workers' => [49, 40, 0, 0, 'not_applicable'],
            'EMIR-003 50 workers' => [50, 50, 0, 1, 'non_compliant'],
            'EMIR-006 round fractional citizen up' => [51, 51, 1, 2, 'non_compliant'],
            'EMIR-004 unskilled citizens excluded by counts' => [100, 80, 1, 2, 'non_compliant'],
            'EMIR-007 configured contribution' => [100, 100, 0, 2, 'non_compliant'],
            'EMIR-002 compliant' => [100, 100, 2, 2, 'compliant']];
    }

    #[DataProvider('selectedSectors')]
    public function test_selected_small_company_sector_and_headcount(int $count, string $sector, string $expected): void
    {
        $rule = ['min_employee_count' => 20, 'max_employee_count' => 49, 'sector_codes_json' => ['SELECTED'], 'required_uae_citizens' => 1];
        $result = (new EmiratisationComplianceService)->calculate(['emiratisation_applicable' => true,
            'emiratisation_category' => 'selected_20_to_49', 'economic_sector_code' => $sector],
            ['total_active_workers' => $count, 'total_active_uae_citizens' => 0], $rule);
        $this->assertSame($expected, $result['compliance_status']);
    }

    public static function selectedSectors(): array
    {
        return ['EMIR-003 19' => [19, 'SELECTED', 'not_applicable'], 'EMIR-005 20 selected' => [20, 'SELECTED', 'non_compliant'],
            'EMIR-005 49 selected' => [49, 'SELECTED', 'non_compliant'], 'EMIR-005 excluded sector' => [25, 'OTHER', 'not_applicable'],
            'EMIR-003 50 exceeds category' => [50, 'SELECTED', 'not_applicable']];
    }
}
