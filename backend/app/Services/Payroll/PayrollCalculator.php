<?php

namespace App\Services\Payroll;

use App\Models\CompanyComplianceSetting;
use App\Models\Employee;
use App\Models\LeavePayCalculationItem;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class PayrollCalculator
{
    public function calculateEmployee(Employee $employee, PayrollPeriod $period): array
    {
        $items = [];
        $grossPay = BigDecimal::zero();
        $totalDeductions = BigDecimal::zero();
        $hasProfileBasicSalary = $employee->basic_salary !== null;
        $basicSalary = BigDecimal::of($employee->basic_salary ?? 0);

        $start = CarbonImmutable::parse($period->period_start)->startOfDay();
        $end = CarbonImmutable::parse($period->period_end)->startOfDay();
        $employmentStart = $employee->hire_date ? CarbonImmutable::parse($employee->hire_date)->max($start) : $start;
        $terminationDate = $employee->terminations()->where('status', '!=', 'cancelled')->whereDate('termination_date', '>=', $employmentStart)->min('last_working_date');
        $employmentEnd = $terminationDate ? CarbonImmutable::parse($terminationDate)->min($end) : $end;
        if ($employee->status === 'terminated' && ! $terminationDate && $employee->contract_end_date) {
            $employmentEnd = CarbonImmutable::parse($employee->contract_end_date)->min($end);
        }
        $policy = CompanyComplianceSetting::where('company_id', $employee->company_id)->value('payroll_day_divisor') ?: 'calendar_30';
        $fraction = in_array($employee->status, ['active', 'on_leave', 'terminated'], true)
            ? $this->monthlyFraction($employmentStart, $employmentEnd, $policy)
            : BigRational::zero();

        if ($fraction->isPositive() && $basicSalary->isPositive()) {
            // Feature flow step 1: salary follows the employed window, including the final partial month.
            $amount = $fraction->multipliedBy($basicSalary)->toScale(2, RoundingMode::HalfUp);
            $items[] = [
                'salary_component_id' => null,
                'label' => 'Basic Salary',
                'type' => 'earning',
                'amount' => $amount->toFloat(),
                'metadata_json' => ['source' => 'employees.basic_salary'],
            ];
            $grossPay = $grossPay->plus($amount);
        }

        $employee->salaryComponents()
            ->with('salaryComponent')
            ->where('status', 'active')
            ->whereDate('effective_from', '<=', $period->period_end)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $period->period_start))
            ->get()
            ->each(function ($assignment) use (&$items, &$grossPay, &$totalDeductions, $hasProfileBasicSalary, $fraction, $start, $end, $employmentStart, $employmentEnd, $policy): void {
                $component = $assignment->salaryComponent;

                if (! $component || $component->status !== 'active' || $fraction->isZero()) {
                    return;
                }

                // A legacy BASIC earning supplies base pay only when the profile has no basic salary.
                if ($hasProfileBasicSalary && $component->type === 'earning' && strcasecmp($component->code, 'BASIC') === 0) {
                    return;
                }

                $assignmentStart = CarbonImmutable::parse($assignment->effective_from);
                if (! $component->is_recurring && ! $assignmentStart->betweenIncluded($start, $end)) {
                    return;
                }

                $componentFraction = BigRational::one();
                if ($component->is_recurring) {
                    $assignmentEnd = $assignment->effective_to ? CarbonImmutable::parse($assignment->effective_to) : $employmentEnd;
                    $componentFraction = $this->monthlyFraction($employmentStart->max($assignmentStart), $employmentEnd->min($assignmentEnd), $policy);
                    if ($componentFraction->isZero()) {
                        return;
                    }
                }

                $type = $component->type === 'deduction' ? 'deduction' : 'earning';
                $amount = $componentFraction->multipliedBy($assignment->amount)->toScale(2, RoundingMode::HalfUp);

                $items[] = [
                    'salary_component_id' => $component->id,
                    'label' => $component->name,
                    'type' => $type,
                    'amount' => $amount->toFloat(),
                    'metadata_json' => [
                        'source' => 'employee_salary_components',
                        'assignment_id' => $assignment->id,
                        'component_code' => $component->code,
                    ],
                ];

                if ($type === 'deduction') {
                    $totalDeductions = $totalDeductions->plus($amount);
                } else {
                    $grossPay = $grossPay->plus($amount);
                }
            });

        // Unpaid leave is deducted only for employed dates in this payroll period.
        $unpaidLeaves = LeaveRequest::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('status', 'approved')->whereHas('leaveType', fn ($query) => $query->where('paid_type', 'unpaid'))
            ->whereDate('start_date', '<=', $employmentEnd)->whereDate('end_date', '>=', $employmentStart)->get();
        foreach ($unpaidLeaves as $leave) {
            $date = CarbonImmutable::parse($leave->start_date)->max($employmentStart);
            $last = CarbonImmutable::parse($leave->end_date)->min($employmentEnd);
            $daysByDivisor = [];
            while ($date->lte($last)) {
                if ($policy !== 'working_days' || ! $date->isWeekend()) {
                    $divisor = $this->dayDivisor($date, $policy);
                    $daysByDivisor[$divisor] = ($daysByDivisor[$divisor] ?? 0) + 1;
                }
                $date = $date->addDay();
            }
            $unpaidFraction = BigRational::zero();
            foreach ($daysByDivisor as $divisor => $days) {
                $unpaidFraction = $unpaidFraction->plus(BigRational::ofFraction($days, $divisor));
            }
            $amount = $unpaidFraction->multipliedBy($employee->monthly_salary ?? $basicSalary)->toScale(2, RoundingMode::HalfUp);
            $items[] = ['salary_component_id' => null, 'label' => 'Unpaid leave deduction', 'type' => 'deduction',
                'amount' => $amount->toFloat(), 'metadata_json' => ['source' => 'leave_requests', 'leave_request_id' => $leave->id, 'payroll_day_divisor' => $policy]];
            $totalDeductions = $totalDeductions->plus($amount);
        }

        $leaveItems = LeavePayCalculationItem::query()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where(function ($q) use ($period): void {
                $q->where('payroll_period_id', $period->id)
                    ->orWhere(function ($q) use ($period): void {
                        $q->whereNull('payroll_period_id')->whereHas('leaveRequest', fn ($leave) => $leave
                            ->whereBetween('end_date', [$period->period_start, $period->period_end]));
                    });
            })
            ->whereHas('leaveRequest', fn ($q) => $q->where('status', 'approved'))
            ->lockForUpdate()->get();
        foreach ($leaveItems as $leaveItem) {
            $amount = BigDecimal::of($leaveItem->deduction_amount);
            $items[] = [
                'salary_component_id' => null,
                'label' => 'Sick leave deduction',
                'type' => 'deduction',
                'amount' => $amount->toFloat(),
                'metadata_json' => ['source' => 'leave_pay_calculation_items', 'leave_pay_calculation_item_id' => $leaveItem->id,
                    'rule_snapshot' => $leaveItem->rule_snapshot_json],
            ];
            $totalDeductions = $totalDeductions->plus($amount);
        }

        $employee->terminations()
            ->whereIn('status', ['draft', 'partially_paid'])
            ->whereBetween('termination_date', [$period->period_start, $period->period_end])
            ->orderBy('termination_date')
            ->get()
            ->each(function ($termination) use (&$items, &$grossPay, &$totalDeductions): void {
                $settlementEarnings = BigDecimal::of($termination->gratuity_amount)
                    ->plus($termination->leave_encashment_amount)
                    ->plus($termination->notice_paid_amount)
                    ->plus($termination->other_earnings_amount);
                if ($settlementEarnings->isLessThan($termination->deductions_amount)) {
                    throw ValidationException::withMessages([
                        'payroll' => ['Final settlement '.$termination->id.' has deductions above its earnings and requires reconciliation before payroll.'],
                    ]);
                }
                $previouslyPaid = BigDecimal::of($termination->paid_amount);
                if ($previouslyPaid->isPositive()) {
                    $items[] = [
                        'salary_component_id' => null,
                        'label' => 'Previous final settlement payment',
                        'type' => 'deduction',
                        'amount' => $previouslyPaid->toFloat(),
                        'metadata_json' => ['source' => 'employee_terminations', 'termination_id' => $termination->id],
                    ];
                    $totalDeductions = $totalDeductions->plus($previouslyPaid);
                }

                // Feature flow step 2: final settlement buckets become auditable payslip items.
                foreach ([
                    'End-of-service gratuity' => ['field' => 'gratuity_amount', 'type' => 'earning'],
                    'Leave encashment' => ['field' => 'leave_encashment_amount', 'type' => 'earning'],
                    'Notice pay' => ['field' => 'notice_paid_amount', 'type' => 'earning'],
                    'Other final settlement earnings' => ['field' => 'other_earnings_amount', 'type' => 'earning'],
                    'Final settlement deductions' => ['field' => 'deductions_amount', 'type' => 'deduction'],
                ] as $label => $config) {
                    $amount = BigDecimal::of($termination->{$config['field']});

                    if ($amount->isNegativeOrZero()) {
                        continue;
                    }

                    $items[] = [
                        'salary_component_id' => null,
                        'label' => $label,
                        'type' => $config['type'],
                        'amount' => $amount->toFloat(),
                        'metadata_json' => [
                            'source' => 'employee_terminations',
                            'termination_id' => $termination->id,
                            'termination_date' => $termination->termination_date->toDateString(),
                            'field' => $config['field'],
                        ],
                    ];

                    if ($config['type'] === 'deduction') {
                        $totalDeductions = $totalDeductions->plus($amount);
                    } else {
                        $grossPay = $grossPay->plus($amount);
                    }
                }
            });

        // Feature flow step 3: generated payslips keep the exact component snapshot used by payroll.
        return [
            'gross_pay' => $grossPay->toFloat(),
            'total_deductions' => $totalDeductions->toFloat(),
            'net_pay' => $grossPay->minus($totalDeductions)->toFloat(),
            'items' => $items,
            'snapshot' => [
                'employee_id' => $employee->id,
                'period_start' => $period->period_start->toDateString(),
                'period_end' => $period->period_end->toDateString(),
                'payroll_day_divisor' => $policy,
                'employment_start' => $employmentStart->toDateString(),
                'employment_end' => $employmentEnd->toDateString(),
                'salary_fraction' => $fraction->toFloat(),
                'items' => $items,
            ],
        ];
    }

    private function monthlyFraction(CarbonImmutable $start, CarbonImmutable $end, string $policy): BigRational
    {
        $fraction = BigRational::zero();
        if ($start->gt($end)) {
            return $fraction;
        }

        for ($month = $start->startOfMonth(); $month->lte($end); $month = $month->addMonth()) {
            $monthEnd = $month->endOfMonth()->startOfDay();
            $windowStart = $start->max($month);
            $windowEnd = $end->min($monthEnd);

            if ($windowStart->equalTo($month) && $windowEnd->equalTo($monthEnd)) {
                $fraction = $fraction->plus(1);

                continue;
            }

            $divisor = $this->dayDivisor($month, $policy);
            $days = min($divisor, $this->paidDays($windowStart, $windowEnd, $policy));
            $fraction = $fraction->plus(BigRational::ofFraction($days, $divisor))->simplified();
        }

        return $fraction;
    }

    private function dayDivisor(CarbonImmutable $date, string $policy): int
    {
        return match ($policy) {
            'actual_calendar_days' => $date->daysInMonth,
            'working_days' => $this->paidDays($date->startOfMonth(), $date->endOfMonth()->startOfDay(), $policy),
            default => 30,
        };
    }

    private function paidDays(CarbonImmutable $start, CarbonImmutable $end, string $policy): int
    {
        $days = 0;
        while ($start->lte($end)) {
            if ($policy !== 'working_days' || ! $start->isWeekend()) {
                $days++;
            }
            $start = $start->addDay();
        }

        return $days;
    }
}
