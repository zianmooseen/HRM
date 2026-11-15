<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class TemporaryLedgerBoundaryStoryTest extends StoryTestCase
{
    private function worker(string $basis = 'hourly', string $rate = '25'): int
    {
        return $this->postJson('/api/temporary-workers', ['name' => 'Synthetic ledger worker', 'branch_id' => $this->branch->id,
            'wage_basis' => $basis, 'rate' => $rate, 'status' => 'active'])->assertCreated()->json('data.worker.id');
    }

    #[DataProvider('earnings')]
    public function test_daily_hourly_fractional_earnings_and_half_up_rounding(string $basis, string $rate, string $quantity, string $amount): void
    {
        $id = $this->worker($basis, $rate);
        $this->postJson('/api/temporary-workers/'.$id.'/entries', ['entry_key' => (string) Str::uuid(), 'kind' => 'work',
            'date' => '2026-11-13', 'quantity' => $quantity])->assertCreated()->assertJsonPath('data.entry.amount', $amount);
        $this->getJson('/api/temporary-workers/'.$id)->assertOk()->assertJsonPath('data.totals.balance', $amount);
    }

    public static function earnings(): array
    {
        return ['TEMP-002 half day' => ['daily', '120', '0.5', '60.00'],
            'TEMP-003 eight hours' => ['hourly', '25', '8', '200.00'],
            'TEMP-004 half up' => ['hourly', '10.01', '0.5', '5.01']];
    }

    #[DataProvider('quantities')]
    public function test_invalid_quantities_and_future_work_do_not_create_ledger_entries(string $basis, string $quantity, string $date): void
    {
        $id = $this->worker($basis);
        $this->postJson('/api/temporary-workers/'.$id.'/entries', ['entry_key' => (string) Str::uuid(), 'kind' => 'work',
            'date' => $date, 'quantity' => $quantity])->assertUnprocessable();
        $this->assertDatabaseCount('temporary_worker_entries', 0);
    }

    public static function quantities(): array
    {
        return ['TEMP-005 daily zero' => ['daily', '0', '2026-11-13'], 'TEMP-005 negative' => ['hourly', '-1', '2026-11-13'],
            'TEMP-005 above day' => ['daily', '1.01', '2026-11-13'], 'TEMP-005 above hours' => ['hourly', '24.01', '2026-11-13'],
            'TEMP-007 future' => ['hourly', '1', '2026-11-15']];
    }

    public function test_partial_then_exact_payment_settles_once_and_overpayment_is_rejected(): void
    {
        $id = $this->worker();
        $path = '/api/temporary-workers/'.$id.'/entries';
        $this->postJson($path, ['entry_key' => (string) Str::uuid(), 'kind' => 'work', 'date' => '2026-11-13', 'quantity' => 8])->assertCreated();
        foreach ([75, 125] as $amount) {
            $this->postJson($path, ['entry_key' => (string) Str::uuid(), 'kind' => 'payment', 'date' => '2026-11-14', 'amount' => $amount, 'method' => 'cash'])->assertCreated();
        }
        $this->getJson('/api/temporary-workers/'.$id)->assertOk()->assertJsonPath('data.totals.paid', '200.00')->assertJsonPath('data.totals.balance', '0.00');
        $this->postJson($path, ['entry_key' => (string) Str::uuid(), 'kind' => 'payment', 'date' => '2026-11-14', 'amount' => '0.01', 'method' => 'cash'])->assertUnprocessable();
        $this->assertDatabaseCount('temporary_worker_entries', 3);
    }
}
