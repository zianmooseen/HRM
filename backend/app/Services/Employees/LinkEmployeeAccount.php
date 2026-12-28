<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class LinkEmployeeAccount
{
    /** The caller owns the transaction and holds the employee row lock. */
    public function create(Employee $employee, array $data, ?int $creatorId): User
    {
        if ($employee->user_id) {
            throw ValidationException::withMessages(['employee_id' => ['Employee already has a login account.']]);
        }

        $account = User::query()->create([
            'name' => ($data['name'] ?? null) ?: $employee->display_name,
            'username' => $data['username'],
            'email' => $data['email'],
            'password' => $data['password'],
            'phone' => $employee->phone,
            'status' => 'active',
        ]);
        $role = Role::query()->where('slug', 'employee')->whereNull('company_id')->firstOrFail();
        $account->roles()->attach($role->id, [
            'company_id' => $employee->company_id,
            'branch_id' => $employee->branch_id,
            'department_id' => $employee->department_id,
            'scope' => 'self',
            'created_by' => $creatorId,
        ]);
        $employee->update(['user_id' => $account->id, 'updated_by' => $creatorId ?? $account->id]);

        return $account;
    }
}
