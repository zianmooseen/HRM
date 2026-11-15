<?php

namespace Tests\Feature;

use App\Models\PayrollPeriod;
use App\Models\Payslip;
use Carbon\CarbonImmutable;
use Tests\Support\StoryTestCase;

class SelfPayBoundaryStoryTest extends StoryTestCase
{
    private function statement(string $date, int $gross = 5000): Payslip
    {
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => substr($date, 0, 8).'01',
            'period_end' => $date, 'pay_date' => $date, 'status' => 'approved']);
        $slip = Payslip::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'payroll_period_id' => $period->id,
            'gross_pay' => $gross, 'total_deductions' => 100, 'net_pay' => $gross - 100, 'status' => 'approved',
            'calculation_snapshot_json' => ['secret' => 'internal-snapshot']]);
        $slip->items()->create(['type' => 'earning', 'label' => 'Basic', 'amount' => $gross, 'metadata_json' => ['secret' => 'internal-metadata']]);

        return $slip;
    }

    public function test_pay_history_paginates_twelve_per_page_without_duplicates_or_internal_metadata(): void
    {
        $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $this->actor->id]);
        $ids = [];
        for ($i = 1; $i <= 13; $i++) {
            $ids[] = $this->statement(CarbonImmutable::parse('2025-01-01')->addMonths($i)->endOfMonth()->toDateString())->id;
        }
        $first = $this->getJson('/api/self/pay/history')->assertOk()->assertJsonCount(12, 'data.statements')->assertJsonPath('data.pagination.total', 13);
        $second = $this->getJson('/api/self/pay/history?page=2')->assertOk()->assertJsonCount(1, 'data.statements');
        $actual = [...array_column($first->json('data.statements'), 'id'), ...array_column($second->json('data.statements'), 'id')];
        $this->assertSame(array_reverse($ids), $actual);
        $this->assertStringNotContainsString('internal-snapshot', $first->getContent());
        $this->assertStringNotContainsString('internal-metadata', $first->getContent());
    }

    public function test_company_timezone_controls_default_year_at_utc_year_boundary(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 21:00:00', 'UTC'));
        $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $this->actor->id]);
        $this->statement('2027-01-01');
        $this->getJson('/api/self/pay')->assertOk()->assertJsonPath('data.ytd.year', 2027)->assertJsonPath('data.ytd.statements', 1);
        $this->getJson('/api/self/pay?year=2026')->assertOk()->assertJsonPath('data.ytd.statements', 0);
    }
}
