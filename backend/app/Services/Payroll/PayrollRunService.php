<?php

namespace App\Services\Payroll;

use App\Models\LeavePayCalculationItem;
use App\Models\PayrollPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PayrollRunService
{
    public function __construct(private readonly PayrollCalculator $calculator) {}

    public function run(PayrollPeriod $period, ?callable $onGenerated = null): int
    {
        $connection = $period->getConnection();
        try {
            return $connection->transaction(function () use ($period, $connection, $onGenerated): int {
                // Reload after synchronization; route-model bindings may already be stale.
                $period = $period->newQuery()->whereKey($period->id)
                    ->lock($connection->getDriverName() === 'pgsql' ? 'for update nowait' : true)->firstOrFail();
                abort_unless(in_array($period->status, ['draft', 'processed'], true) && ! $period->locked_at, 422, 'Only unlocked draft or processed payroll periods can be generated.');
                $before = $period->toArray();
                $created = 0;

                $period->payslips()->delete();

                $period->company->employees()
                    ->where(function ($query) use ($period): void {
                        // Feature flow step 1: payroll includes active employees plus terminated employees with unpaid settlements in this period.
                        $query
                            ->where('status', 'active')
                            ->orWhereHas('terminations', function ($terminationQuery) use ($period): void {
                                $terminationQuery
                                    ->whereIn('status', ['draft', 'partially_paid'])
                                    ->whereBetween('termination_date', [$period->period_start, $period->period_end]);
                            });
                    })
                    ->orderBy('id')
                    ->get()
                    ->each(function ($employee) use ($period, &$created): void {
                        $calculation = $this->calculator->calculateEmployee($employee, $period);
                        if ($calculation['net_pay'] < 0) {
                            throw ValidationException::withMessages(['payroll' => ['Payroll would produce negative net pay for employee '.$employee->id.'.']]);
                        }

                        // Feature flow step 2: payroll run regenerates draft payslips from current active salary data.
                        $payslip = $period->payslips()->create([
                            'company_id' => $period->company_id,
                            'employee_id' => $employee->id,
                            'gross_pay' => $calculation['gross_pay'],
                            'total_deductions' => $calculation['total_deductions'],
                            'net_pay' => $calculation['net_pay'],
                            'status' => 'draft',
                            'calculation_snapshot_json' => $calculation['snapshot'],
                        ]);

                        foreach ($calculation['items'] as $item) {
                            $payslip->items()->create($item);
                            if (($item['metadata_json']['source'] ?? null) === 'leave_pay_calculation_items') {
                                LeavePayCalculationItem::whereKey($item['metadata_json']['leave_pay_calculation_item_id'])
                                    ->update(['payroll_period_id' => $period->id]);
                            }
                        }

                        $created++;
                    });

                $period->update(['status' => 'processed']);

                if ($onGenerated) {
                    $onGenerated($period, $before);
                }

                return $created;
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '55P03') {
                throw new HttpException(409, 'Payroll generation is already in progress. Retry after it completes.', $exception);
            }
            throw $exception;
        }
    }
}
