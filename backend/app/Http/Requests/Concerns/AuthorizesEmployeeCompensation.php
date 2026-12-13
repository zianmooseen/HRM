<?php

namespace App\Http\Requests\Concerns;

use App\Services\Auth\CompanyAccess;

trait AuthorizesEmployeeCompensation
{
    // The only salary columns accepted by employee writes; aliases/containers are
    // reserved so a malformed or nested salary submission never creates a draft.
    public function submitsCompensation(): bool
    {
        $contains = function (array $input) use (&$contains): bool {
            foreach ($input as $key => $value) {
                if (in_array($key, ['basic_salary', 'monthly_salary', 'salary', 'compensation', 'salary_components', 'employee_salary_components'], true)
                    || (is_array($value) && $contains($value))) {
                    return true;
                }
            }

            return false;
        };

        return $contains($this->all());
    }

    public function authorize(): bool
    {
        if ($this->submitsCompensation()) {
            $user = $this->user();
            abort_unless($user, 403);
            $user->loadMissing('roles.permissions');
            app(CompanyAccess::class)->ensurePermission($user, 'payroll.run');
        }

        return true;
    }
}
