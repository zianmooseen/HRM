<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Employee\CreateEmployeeAccountRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Employees\LinkEmployeeAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class EmployeeAccountController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly LinkEmployeeAccount $accounts,
    ) {}

    public function store(CreateEmployeeAccountRequest $request, Employee $employee): JsonResponse
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, 'employees.update');
        $company = $this->access->ensureCompany($user);
        abort_unless($employee->company_id === $company->id, 403, 'You are not authorized to perform this action.');

        $data = $request->validated();
        $account = $employee->getConnection()->transaction(function () use ($request, $employee, $company, $data): User {
            $locked = Employee::whereKey($employee->id)->where('company_id', $company->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canAccessEmployee($request->user(), $locked, 'employees.update'), 403);
            $before = $locked->toArray();
            $account = $this->accounts->create($locked, $data, $request->user()->id);
            $this->audit->log($request, 'employee.account_created', $locked, $before, $locked->toArray());

            return $account;
        });

        return $this->success('Employee account created.', [
            'employee' => new EmployeeResource($employee->fresh()->load(['branch', 'department', 'jobTitle'])),
            'user' => [
                'id' => $account->id,
                'name' => $account->name,
                'username' => $account->username,
                'email' => $account->email,
            ],
        ], 201);
    }
}
