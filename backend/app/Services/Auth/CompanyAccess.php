<?php

namespace App\Services\Auth;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;

class CompanyAccess
{
    public function currentCompany(User $user): ?Company
    {
        if ($context = OrganizationContext::current()) {
            return Company::query()->find($context->companyId);
        }

        if ($user->hasRole('super_admin')) {
            return Company::query()->orderBy('id')->first();
        }

        return $user->currentCompany();
    }

    public function ensurePermission(User $user, string $permission): void
    {
        abort_unless($user->hasPermission($permission), 403, 'You are not authorized to perform this action.');
    }

    public function ensureCompany(User $user): Company
    {
        $company = $this->currentCompany($user);

        abort_unless($company, 403, 'No company scope is assigned to this user.');

        return $company;
    }

    public function isSelfService(User $user): bool
    {
        return $user->hasRole('employee')
            && ! $user->roles->whereIn('slug', ['super_admin', 'company_admin', 'hr_manager', 'payroll_manager', 'department_manager'])->count();
    }

    public function canAccessEmployee(User $user, Employee $employee, string $permission): bool
    {
        return $user->roles->contains(function ($role) use ($user, $employee, $permission): bool {
            if (! $role->permissions->contains('slug', $permission)) {
                return false;
            }
            if ($role->slug === 'super_admin' && $role->pivot->scope === 'global') {
                return true;
            }
            if ((int) $role->pivot->company_id !== (int) $employee->company_id) {
                return false;
            }

            return match ($role->pivot->scope) {
                'company' => true,
                'branch' => $role->pivot->branch_id && (int) $role->pivot->branch_id === (int) $employee->branch_id,
                'department' => $role->pivot->department_id && (int) $role->pivot->department_id === (int) $employee->department_id,
                'self' => (int) $employee->user_id === (int) $user->id,
                default => false,
            };
        });
    }

    public function employeeFor(User $user): ?Employee
    {
        if ($user->relationLoaded('employeeRecord')) {
            return $user->employeeRecord;
        }

        return $user->employeeRecord()->first();
    }
}
