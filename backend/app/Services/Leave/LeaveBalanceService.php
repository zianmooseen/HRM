<?php

namespace App\Services\Leave;

use App\Models\CompanyComplianceSetting;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use Illuminate\Validation\ValidationException;

class LeaveBalanceService
{
    public function upsertEntitlement(array $data): EmployeeLeaveBalance
    {
        return (new EmployeeLeaveBalance)->getConnection()->transaction(function () use ($data) {
            Employee::whereKey($data['employee_id'])->where('company_id', $data['company_id'])->lockForUpdate()->firstOrFail();
            $balance = EmployeeLeaveBalance::query()->lockForUpdate()->firstOrNew([
                'company_id' => $data['company_id'],
                'employee_id' => $data['employee_id'],
                'leave_type_id' => $data['leave_type_id'],
                'leave_year' => $data['leave_year'],
            ]);

            $settings = CompanyComplianceSetting::where('company_id', $data['company_id'])->first();
            if ($data['carried_forward_days'] > (float) $balance->carried_forward_days && (! $settings?->annual_leave_carry_forward_allowed || ($settings->annual_leave_max_carry_forward_days !== null && $data['carried_forward_days'] > $settings->annual_leave_max_carry_forward_days))) {
                throw ValidationException::withMessages(['carried_forward_days' => ['Carry-forward exceeds the company policy.']]);
            }

            $balance->fill([
                'opening_balance' => $data['opening_balance'],
                'accrued_days' => $data['accrued_days'],
                'carried_forward_days' => $data['carried_forward_days'],
                'adjusted_days' => $data['adjusted_days'],
                'encashed_days' => $data['encashed_days'] ?? $balance->encashed_days ?? 0,
            ]);

            $this->recalculate($balance);

            return $balance;
        });
    }

    public function addPending(LeaveRequest $request): EmployeeLeaveBalance
    {
        return $request->getConnection()->transaction(function () use ($request) {
            Employee::whereKey($request->employee_id)->where('company_id', $request->company_id)->lockForUpdate()->firstOrFail();

            return $this->moveDays($request, 'pending');
        });
    }

    public function approve(LeaveRequest $request): EmployeeLeaveBalance
    {
        return $request->getConnection()->transaction(function () use ($request) {
            Employee::whereKey($request->employee_id)->where('company_id', $request->company_id)->lockForUpdate()->firstOrFail();

            return $this->moveDays($request, 'approve');
        });
    }

    public function reject(LeaveRequest $request): EmployeeLeaveBalance
    {
        return $request->getConnection()->transaction(function () use ($request) {
            Employee::whereKey($request->employee_id)->where('company_id', $request->company_id)->lockForUpdate()->firstOrFail();

            return $this->moveDays($request, 'reject');
        });
    }

    public function releaseApproved(LeaveRequest $request): EmployeeLeaveBalance
    {
        return $request->getConnection()->transaction(function () use ($request) {
            Employee::whereKey($request->employee_id)->where('company_id', $request->company_id)->lockForUpdate()->firstOrFail();

            return $this->moveDays($request, 'release_approved');
        });
    }

    private function allocations(LeaveRequest $request): array
    {
        if (isset($request->day_calculation_json['working_days_by_year'])) {
            $allocations = $request->day_calculation_json['working_days_by_year'];
            ksort($allocations, SORT_NUMERIC);

            return $allocations;
        }
        if ($request->start_date->year === $request->end_date->year) {
            return [$request->start_date->year => (float) $request->working_days];
        }
        // Older requests have no year snapshot; retain their original excluded holiday dates.
        $days = [];
        $excluded = array_column($request->day_calculation_json['excluded_public_holidays'] ?? [], 'date');
        for ($date = $request->start_date->copy(); $date->lte($request->end_date); $date->addDay()) {
            if (! $date->isWeekend() && ! in_array($date->toDateString(), $excluded, true)) {
                $days[$date->year] = ($days[$date->year] ?? 0) + 1;
            }
        }

        return $days;
    }

    private function moveDays(LeaveRequest $request, string $operation): EmployeeLeaveBalance
    {
        $first = null;
        foreach ($this->allocations($request) as $year => $days) {
            $balance = $this->balanceFor($request, (int) $year);
            if ($operation === 'release_approved') {
                $balance->used_days = max(0, (float) $balance->used_days - $days);
            } else {
                $balance->pending_days = $operation === 'pending'
                    ? (float) $balance->pending_days + $days
                    : max(0, (float) $balance->pending_days - $days);
            }
            if ($operation === 'approve') {
                $balance->used_days = (float) $balance->used_days + $days;
            }
            $this->recalculate($balance);
            $first ??= $balance;
        }

        return $first ?? $this->balanceFor($request, $request->start_date->year);
    }

    public function availableDaysBeforeApproval(LeaveRequest $request): float
    {
        $slack = INF;
        foreach ($this->allocations($request) as $year => $days) {
            $balance = $this->balanceFor($request, (int) $year);
            $entitlement = $this->entitlementDays($balance);
            if ($entitlement > 0) {
                $available = $entitlement - (float) $balance->used_days
                    - max(0, (float) $balance->pending_days - $days) - (float) $balance->encashed_days;
                $slack = min($slack, $available - $days);
            }
        }

        return (float) $request->working_days + $slack;
    }

    public function hasConfiguredEntitlement(LeaveRequest $request): bool
    {
        foreach ($this->allocations($request) as $year => $days) {
            if ($this->entitlementDays($this->balanceFor($request, (int) $year)) > 0) {
                return true;
            }
        }

        return false;
    }

    private function balanceFor(LeaveRequest $request, int $year): EmployeeLeaveBalance
    {
        return EmployeeLeaveBalance::query()->lockForUpdate()->firstOrCreate([
            'company_id' => $request->company_id,
            'employee_id' => $request->employee_id,
            'leave_type_id' => $request->leave_type_id,
            'leave_year' => $year,
        ]);
    }

    private function recalculate(EmployeeLeaveBalance $balance): void
    {
        // Feature flow step 2: keep balance math explicit so payroll/reporting can audit each bucket later.
        $balance->closing_balance =
            (float) $balance->opening_balance
            + (float) $balance->accrued_days
            + (float) $balance->carried_forward_days
            + (float) $balance->adjusted_days
            - (float) $balance->used_days
            - (float) $balance->pending_days
            - (float) $balance->encashed_days;

        $balance->save();
    }

    private function entitlementDays(EmployeeLeaveBalance $balance): float
    {
        return (float) $balance->opening_balance
            + (float) $balance->accrued_days
            + (float) $balance->carried_forward_days
            + (float) $balance->adjusted_days;
    }
}
