<?php

namespace App\Services\Payroll;

use App\Models\CompanyComplianceSetting;
use App\Models\Employee;
use App\Models\LeavePayCalculationItem;
use App\Models\LeaveRequest;
use App\Models\PayrollPeriod;
use Carbon\CarbonImmutable;

class PayrollCalculator
{
    public function calculateEmployee(Employee $employee, PayrollPeriod $period): array
    {
        $items = [];
        $grossPay = 0.0;
        $totalDeductions = 0.0;
        $hasProfileBasicSalary = $employee->basic_salary !== null;
        $basicSalary = (float) ($employee->basic_salary ?? 0);

        $start = CarbonImmutable::parse($period->period_start)->startOfDay();
        $end = CarbonImmutable::parse($period->period_end)->startOfDay();
        $employmentStart = $employee->hire_date ? CarbonImmutable::parse($employee->hire_date)->max($start) : $start;
        $terminationDate = $employee->terminations()->where('status', '!=', 'cancelled')->whereDate('termination_date', '>=', $employmentStart)->min('last_working_date');
        $employmentEnd = $terminationDate ? CarbonImmutable::parse($terminationDate)->min($end) : $end;
        if ($employee->status === 'terminated' && ! $terminationDate && $employee->contract_end_date) {
            $employmentEnd = CarbonImmutable::parse($employee->contract_end_date)->min($end);
        }
        $policy = CompanyComplianceSetting::where('company_id', $employee->company_id)->value('payroll_day_divisor') ?: 'calendar_30';
        $fraction = 0.0;
        if ($employmentStart->lte($employmentEnd) && in_array($employee->status, ['active', 'on_leave', 'terminated'], true)) {
            $month = $start->startOfMonth();
            while ($month->lte($end)) {
                $windowStart = $employmentStart->max($month);
                $windowEnd = $employmentEnd->min($month->endOfMonth()->startOfDay());
                if ($windowStart->lte($windowEnd)) {
                    $divisor = $this->dayDivisor($month, $policy);
                    $days = $this->paidDays($windowStart, $windowEnd, $policy);
                    $fraction += $windowStart->equalTo($month) && $windowEnd->equalTo($month->endOfMonth()->startOfDay())
                        ? 1.0 : min(1.0, $days / $divisor);
                }
                $month = $month->addMonth();
            }
        }

        if ($fraction > 0 && $basicSalary > 0) {
            // Feature flow step 1: salary follows the employed window, including the final partial month.
            $items[] = [
                'salary_component_id' => null,
                'label' => 'Basic Salary',
                'type' => 'earning',
                'amount' => round($basicSalary * $fraction, 2),
                'metadata_json' => ['source' => 'employees.basic_salary'],
            ];
            $grossPay += round($basicSalary * $fraction, 2);
        }

        $employee->salaryComponents()
            ->with('salaryComponent')
            ->where('status', 'active')
            ->whereDate('effective_from', '<=', $period->period_end)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $period->period_start))
            ->get()
            ->each(function ($assignment) use (&$items, &$grossPay, &$totalDeductions, $hasProfileBasicSalary, $fraction, $start, $end): void {
                $component = $assignment->salaryComponent;

                if (! $component || $component->status !== 'active' || $fraction <= 0) {
                    return;
                }

                // A legacy BASIC earning supplies base pay only when the profile has no basic salary.
                if ($hasProfileBasicSalary && $component->type === 'earning' && strcasecmp($component->code, 'BASIC') === 0) {
                    return;
                }

                if (! $component->is_recurring && ! CarbonImmutable::parse($assignment->effective_from)->betweenIncluded($start, $end)) {
                    return;
                }

                $type = $component->type === 'deduction' ? 'deduction' : 'earning';
                $amount = round((float) $assignment->amount * ($component->is_recurring ? $fraction : 1), 2);

                $items[] = [
                    'salary_component_id' => $component->id,
                    'label' => $component->name,
                    'type' => $type,
                    'amount' => $amount,
                    'metadata_json' => [
                        'source' => 'employee_salary_components',
                        'assignment_id' => $assignment->id,
                        'component_code' => $component->code,
                    ],
                ];

                if ($type === 'deduction') {
                    $totalDeductions += $amount;
                } else {
                    $grossPay += $amount;
                }
            });

        // Unpaid leave is deducted only for employed dates in this payroll period.
        $unpaidLeaves = LeaveRequest::where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('status', 'approved')->whereHas('leaveType', fn ($query) => $query->where('paid_type', 'unpaid'))
            ->whereDate('start_date', '<=', $employmentEnd)->whereDate('end_date', '>=', $employmentStart)->get();
        foreach ($unpaidLeaves as $leave) {
            $date = CarbonImmutable::parse($leave->start_date)->max($employmentStart);
            $last = CarbonImmutable::parse($leave->end_date)->min($employmentEnd);
            $amount = 0.0;
            while ($date->lte($last)) {
                if ($policy !== 'working_days' || ! $date->isWeekend()) {
                    $amount += (float) ($employee->monthly_salary ?? $basicSalary) / $this->dayDivisor($date, $policy);
                }
                $date = $date->addDay();
            }
            $amount = round($amount, 2);
            $items[] = ['salary_component_id' => null, 'label' => 'Unpaid leave deduction', 'type' => 'deduction',
                'amount' => $amount, 'metadata_json' => ['source' => 'leave_requests', 'leave_request_id' => $leave->id, 'payroll_day_divisor' => $policy]];
            $totalDeductions += $amount;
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
            $amount = (float) $leaveItem->deduction_amount;
            $items[] = [
                'salary_component_id' => null,
                'label' => 'Sick leave deduction',
                'type' => 'deduction',
                'amount' => $amount,
                'metadata_json' => ['source' => 'leave_pay_calculation_items', 'leave_pay_calculation_item_id' => $leaveItem->id,
                    'rule_snapshot' => $leaveItem->rule_snapshot_json],
            ];
            $totalDeductions += $amount;
        }

        $employee->terminations()
            ->whereIn('status', ['draft', 'partially_paid'])
            ->whereBetween('termination_date', [$period->period_start, $period->period_end])
            ->orderBy('termination_date')
            ->get()
            ->each(function ($termination) use (&$items, &$grossPay, &$totalDeductions): void {
                // Feature flow step 2: final settlement buckets become auditable payslip items.
                foreach ([
                    'End-of-service gratuity' => ['field' => 'gratuity_amount', 'type' => 'earning'],
                    'Leave encashment' => ['field' => 'leave_encashment_amount', 'type' => 'earning'],
                    'Notice pay' => ['field' => 'notice_paid_amount', 'type' => 'earning'],
                    'Other final settlement earnings' => ['field' => 'other_earnings_amount', 'type' => 'earning'],
                    'Final settlement deductions' => ['field' => 'deductions_amount', 'type' => 'deduction'],
                ] as $label => $config) {
                    $amount = (float) $termination->{$config['field']};

                    if ($amount <= 0) {
                        continue;
                    }

                    $items[] = [
                        'salary_component_id' => null,
                        'label' => $label,
                        'type' => $config['type'],
                        'amount' => $amount,
                        'metadata_json' => [
                            'source' => 'employee_terminations',
                            'termination_id' => $termination->id,
                            'termination_date' => $termination->termination_date->toDateString(),
                            'field' => $config['field'],
                        ],
                    ];

                    if ($config['type'] === 'deduction') {
                        $totalDeductions += $amount;
                    } else {
                        $grossPay += $amount;
                    }
                }
            });

        // Feature flow step 3: generated payslips keep the exact component snapshot used by payroll.
        return [
            'gross_pay' => $grossPay,
            'total_deductions' => $totalDeductions,
            'net_pay' => $grossPay - $totalDeductions,
            'items' => $items,
            'snapshot' => [
                'employee_id' => $employee->id,
                'period_start' => $period->period_start->toDateString(),
                'period_end' => $period->period_end->toDateString(),
                'payroll_day_divisor' => $policy,
                'employment_start' => $employmentStart->toDateString(),
                'employment_end' => $employmentEnd->toDateString(),
                'salary_fraction' => $fraction,
                'items' => $items,
            ],
        ];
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
