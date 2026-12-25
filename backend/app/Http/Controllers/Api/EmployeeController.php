<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\EmployeeVersionConflict;
use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Employee\StoreEmployeeRequest;
use App\Http\Requests\Employee\UpdateEmployeeRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Scopes\OrganizationScope;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Payroll\WpsReadinessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly WpsReadinessService $wpsReadiness,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'employees.view');

        $query = Employee::query()->where('company_id', $company->id)
            ->with(['branch', 'department', 'jobTitle', 'manager', 'governmentProfile'])
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('branch_id'), fn ($query, $branchId) => $query->where('branch_id', (int) $branchId))
            ->when($request->query('department_id'), fn ($query, $departmentId) => $query->where('department_id', (int) $departmentId))
            ->when($request->query('contract_expiring_days'), function ($query, $days): void {
                // Feature flow step 1: contract expiry filters power dashboard reminders without client-side date guessing.
                $today = CarbonImmutable::today();
                $query
                    ->whereIn('status', ['active', 'onboarding', 'on_leave', 'suspended'])
                    ->whereNotNull('contract_end_date')
                    ->whereBetween('contract_end_date', [$today->toDateString(), $today->addDays((int) $days)->toDateString()]);
            })
            ->when($request->query('search'), fn ($query, $search) => $this->filterDirectorySearch($query, (string) $search));

        $this->access->scopeEmployees($query, $request->user(), 'employees.view');
        $query->orderBy('display_name')->orderBy('id');

        $shouldPaginate = ($request->query->has('page') || $request->query->has('per_page')) && ! $request->query('wps_status');
        if ($shouldPaginate) {
            $perPage = min(max((int) $request->query('per_page', 25), 1), 200);
            $paginator = $query->paginate($perPage);

            return $this->success('Employees retrieved.', [
                'employees' => EmployeeResource::collection($paginator->getCollection()),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
            ]);
        }

        $employees = $query->get();

        if ($request->query('wps_status')) {
            $employees = $employees
                ->filter(function (Employee $employee) use ($request): bool {
                    $missing = $this->wpsReadiness->employeeMissingFields($employee);

                    return match ($request->query('wps_status')) {
                        'ready' => $missing === [],
                        'missing_details' => $missing !== [],
                        'invalid_iban' => in_array('bank_iban_invalid', $missing, true),
                        'missing_work_permit' => in_array('work_permit_number', $missing, true),
                        default => true,
                    };
                })
                ->values();
        }

        return $this->success('Employees retrieved.', [
            'employees' => EmployeeResource::collection($employees),
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $company = $this->company($request, 'employees.view');
        $input = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'manager_for' => ['nullable', 'integer', 'min:1']]);
        $query = Employee::query()->where('company_id', $company->id);
        $this->access->scopeEmployees($query, $request->user(), 'employees.view');

        if (isset($input['manager_for'])) {
            $subject = (clone $query)->findOrFail($input['manager_for']);
            // UNION visits each ID once, including in a damaged reporting graph.
            $query->whereRaw('employees.id not in (
                with recursive reports(id) as (
                    select id from employees where company_id = ? and id = ?
                    union
                    select employees.id from employees join reports on employees.manager_employee_id = reports.id
                    where employees.company_id = ?
                ) select id from reports
            )', [$company->id, $subject->id, $company->id]);
        }

        if (isset($input['search']) && trim($input['search']) !== '') {
            $this->filterDirectorySearch($query, trim($input['search']));
        }

        return $this->success('Employee options retrieved.', [
            'employees' => $query->orderBy('display_name')->orderBy('id')->limit(40)
                ->get(['id', 'display_name', 'employee_code']),
        ]);
    }

    private function filterDirectorySearch(\Illuminate\Database\Eloquent\Builder $query, string $search): void
    {
        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->where(fn ($inner) => $inner
            ->whereRaw("employee_code LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("display_name LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("work_email LIKE ? ESCAPE '!'", [$pattern]));
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $company = $this->company($request, 'employees.create');
        $data = $this->validated($request, $company->id);

        $target = new Employee([...$data, 'company_id' => $company->id]);
        abort_unless($this->access->canAccessEmployee($request->user(), $target, 'employees.create'), 403);
        if ($request->submitsCompensation()) {
            abort_unless($this->access->canAccessEmployee($request->user(), $target, 'payroll.run'), 403);
        }

        $this->ensureUniqueEmployeeCode($company->id, $data['employee_code']);

        $employee = $company->employees()->create([
            ...$data,
            'display_name' => ($data['display_name'] ?? null) ?: trim($data['first_name'].' '.$data['last_name']),
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        if ($data['hire_date'] ?? null) {
            // Feature flow step 1: employee hire creates the first auditable service period.
            $employee->servicePeriods()->create([
                'company_id' => $company->id,
                'start_date' => $data['contract_start_date'] ?? $data['hire_date'],
                'end_date' => $data['contract_end_date'] ?? null,
                'employment_type' => $data['employment_type'] ?? null,
                'contract_type' => $data['contract_type'] ?? null,
                'status' => in_array($employee->status, ['terminated', 'archived'], true) ? 'ended' : 'active',
                'change_reason' => 'Initial hire',
                'created_by' => $request->user()->id,
            ]);
        }

        $this->audit->log($request, 'employee.created', $employee, null, $employee->toArray());

        return $this->success('Employee created.', [
            'employee' => new EmployeeResource($employee->load(['branch', 'department', 'jobTitle', 'manager', 'governmentProfile'])),
        ], 201);
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        $company = $this->company($request, 'employees.view');
        $this->ensureOwned($employee, $company->id);
        abort_unless($this->access->canAccessEmployee($request->user(), $employee, 'employees.view'), 404, 'Employee not found.');

        return $this->success('Employee retrieved.', [
            'employee' => new EmployeeResource($employee->load(['branch', 'department', 'jobTitle', 'manager', 'governmentProfile'])),
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $company = $this->company($request, 'employees.update');
        $this->ensureOwned($employee, $company->id);
        abort_unless($this->access->canAccessEmployee($request->user(), $employee, 'employees.update'), 404, 'Employee not found.');

        $data = $this->validated($request, $company->id);
        if ((int) $data['version'] !== (int) $employee->version) {
            throw new EmployeeVersionConflict;
        }
        unset($data['version']);
        $this->ensureUniqueEmployeeCode($company->id, $data['employee_code'], $employee->id);

        $target = (clone $employee)->fill($data);
        abort_unless($this->access->canAccessEmployee($request->user(), $target, 'employees.update'), 403);
        if ($request->submitsCompensation()) {
            abort_unless($this->access->canAccessEmployee($request->user(), $employee, 'payroll.run')
                && $this->access->canAccessEmployee($request->user(), $target, 'payroll.run'), 403);
        }
        $employee->getConnection()->transaction(function () use ($request, $employee, $data): void {
            $before = $employee->toArray();
            // Force a conditional revision check even when all editable fields are unchanged.
            $employee->version = (int) $employee->getRawOriginal('version') + 1;
            $employee->update([
                ...$data,
                'display_name' => ($data['display_name'] ?? null) ?: trim($data['first_name'].' '.$data['last_name']),
                'updated_by' => $request->user()->id,
            ]);

            $this->audit->log($request, 'employee.updated', $employee, $before, $employee->fresh()->toArray());

        });

        return $this->success('Employee updated.', [
            'employee' => new EmployeeResource($employee->fresh()->load(['branch', 'department', 'jobTitle', 'manager', 'governmentProfile'])),
        ]);
    }

    public function destroy(Request $request, Employee $employee): JsonResponse
    {
        $company = $this->company($request, 'employees.delete');
        $this->ensureOwned($employee, $company->id);
        abort_unless($this->access->canAccessEmployee($request->user(), $employee, 'employees.delete'), 404, 'Employee not found.');

        $before = $employee->toArray();
        $employee->delete();
        $this->audit->log($request, 'employee.deleted', $employee, $before, null);

        return $this->success('Employee deleted.');
    }

    private function company(Request $request, string $permission)
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, $permission);

        return $this->access->ensureCompany($user);
    }

    private function validated(StoreEmployeeRequest $request, int $companyId): array
    {
        if ($request->submitsCompensation() && $request->exists('company_id')) {
            $submittedCompany = $request->input('company_id');
            abort_unless(is_scalar($submittedCompany) && (string) $submittedCompany === (string) $companyId, 422, 'Company must match the selected company.');
        }
        $data = $request->validated();

        foreach ([
            'branch_id' => Branch::class,
            'department_id' => Department::class,
            'job_title_id' => JobTitle::class,
        ] as $field => $model) {
            if ($data[$field] ?? null) {
                abort_unless($model::query()->whereKey($data[$field])->where('company_id', $companyId)->exists(), 422, "Selected {$field} is invalid.");
            }
        }

        if ($data['manager_employee_id'] ?? null) {
            $manager = Employee::whereKey($data['manager_employee_id'])->where('company_id', $companyId)->first();
            if (! $manager || ! $this->access->canAccessEmployee($request->user(), $manager, 'employees.view')) {
                throw ValidationException::withMessages(['manager_employee_id' => ['Select a manager in the same company and your authorized organizational scope.']]);
            }
        }

        return $data;
    }

    private function ensureOwned(Employee $employee, int $companyId): void
    {
        abort_unless($employee->company_id === $companyId, 403, 'You are not authorized to perform this action.');
    }

    private function ensureUniqueEmployeeCode(int $companyId, string $employeeCode, ?int $ignoreId = null): void
    {
        $exists = Employee::query()
            ->withoutGlobalScope(OrganizationScope::class)
            ->where('company_id', $companyId)
            ->where('employee_code', $employeeCode)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['employee_code' => ['The employee code is already used for this company.']]);
        }
    }
}
