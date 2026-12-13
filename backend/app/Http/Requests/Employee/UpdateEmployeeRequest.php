<?php

namespace App\Http\Requests\Employee;

use App\Services\Auth\CompanyAccess;

class UpdateEmployeeRequest extends StoreEmployeeRequest
{
    public function authorize(): bool
    {
        parent::authorize();
        $user = $this->user();
        abort_unless($user, 403);
        $user->loadMissing('roles.permissions');
        $access = app(CompanyAccess::class);
        $access->ensurePermission($user, 'employees.update');
        abort_unless($access->canAccessEmployee($user, $this->route('employee'), 'employees.update'), 404);

        return true;
    }

    public function rules(): array
    {
        return [...parent::rules(), 'version' => ['required', 'integer', 'min:1']];
    }
}
