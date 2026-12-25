<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Audit\PlatformAuditLogIndexRequest;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Services\Audit\AuditReferenceLabels;
use App\Services\Auth\CompanyAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class AuditLogController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(private readonly CompanyAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request);

        return $this->listing($request, AuditLog::query()->where('company_id', $company->id));
    }

    public function platformIndex(PlatformAuditLogIndexRequest $request): JsonResponse
    {
        $this->access->ensurePermission($request->user()->loadMissing('roles.permissions'), 'audit_logs.view');

        return $this->listing($request, $this->platformQuery(), platform: true);
    }

    public function platformShow(Request $request, string $id): JsonResponse
    {
        $this->access->ensurePermission($request->user()->loadMissing('roles.permissions'), 'audit_logs.view');
        abort_unless(filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);
        $log = $this->platformQuery()->findOrFail($id);

        return $this->success('Audit log retrieved.', [
            'audit_log' => $this->logRow($log, $request->user(), includeSnapshots: true, platform: true),
        ]);
    }

    private function platformQuery(): Builder
    {
        // Platform history never enters client storage or inherits an HR branch/company selection.
        return AuditLog::on(config('tenancy.central_connection'))->withoutGlobalScope(OrganizationScope::class);
    }

    private function listing(Request $request, Builder $query, bool $platform = false): JsonResponse
    {
        $user = $request->user();
        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);

        $logs = $query
            ->when($platform && $request->query('company_id'), fn ($query) => $query->where('company_id', $request->query('company_id')))
            ->when($request->query('action'), fn ($query, $action) => $query->where('action', 'like', '%'.$action.'%'))
            ->when($request->query('module'), fn ($query, $module) => $query->where('action', 'like', $module.'.%'))
            ->when($request->query('actor_user_id'), fn ($query, $actorId) => $query->where('actor_user_id', $actorId))
            ->when($request->query('date_from'), fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($request->query('date_to'), fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when(! $platform && $request->query('employee_id'), function ($query) use ($request): void {
                $employeeId = $request->query('employee_id');
                $query->where(function ($inner) use ($employeeId): void {
                    $inner
                        ->where(function ($employeeQuery) use ($employeeId): void {
                            $employeeQuery
                                ->where('auditable_type', Employee::class)
                                ->where('auditable_id', $employeeId);
                        })
                        ->orWhere('before_json->employee_id', $employeeId)
                        ->orWhere('after_json->employee_id', $employeeId);
                });
            })
            ->latest('id')
            ->paginate($perPage);

        return $this->success('Audit logs retrieved.', [
            'audit_logs' => $logs->getCollection()
                ->map(fn (AuditLog $log) => $this->logRow($log, $user, includeSnapshots: false, platform: $platform))
                ->all(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
            'filters' => [
                'modules' => $platform
                    ? ['subscription_plan', 'company_subscription', 'billing_invoice', 'client', 'wps_provider']
                    : ['employee', 'employee_contract', 'employee_termination', 'document', 'attendance', 'leave_request', 'leave_balance', 'payroll_period', 'public_holiday', 'company_compliance_settings', 'emiratisation_snapshot'],
            ],
        ]);
    }

    public function show(Request $request, AuditLog $auditLog): JsonResponse
    {
        $company = $this->company($request);
        abort_unless((int) $auditLog->company_id === (int) $company->id, 404);

        return $this->success('Audit log retrieved.', [
            'audit_log' => $this->logRow($auditLog, $request->user(), includeSnapshots: true),
        ]);
    }

    private function logRow(AuditLog $log, $user, bool $includeSnapshots, bool $platform = false): array
    {
        $canViewSnapshots = $includeSnapshots && $this->canViewSnapshots($log, $user, $platform);
        $before = $canViewSnapshots ? $this->employeeSnapshot($log, $log->before_json, $user) : null;
        $after = $canViewSnapshots ? $this->employeeSnapshot($log, $log->after_json, $user) : null;
        $redacted = clone $log;
        $redacted->before_json = $before;
        $redacted->after_json = $after;

        return [
            'id' => $log->id,
            'company_id' => $log->company_id,
            'actor_user_id' => $log->actor_user_id,
            'action' => $log->action,
            'module' => $this->moduleFromAction($log->action),
            'auditable_type' => class_basename($log->auditable_type),
            'auditable_id' => $log->auditable_id,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'created_at' => optional($log->created_at)->toIso8601String(),
            'snapshots_visible' => $canViewSnapshots,
            'reference_labels' => $canViewSnapshots && ! $platform ? app(AuditReferenceLabels::class)->forLog($redacted, $user) : [],
            'employees' => $canViewSnapshots && ! $platform ? $this->employeeContext($redacted) : [],
            'before' => $before,
            'after' => $after,
        ];
    }

    private function employeeSnapshot(AuditLog $log, ?array $snapshot, $user): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        $hidden = ['password', 'password_hash', 'remember_token', 'bootstrap_payload', 'token', 'access_token', 'refresh_token'];
        if (! $this->hasSnapshotPermission($log, $user, 'employees.view_salary')) {
            array_push($hidden, 'basic_salary', 'monthly_salary', 'bank_name', 'bank_iban', 'bank_routing_code', 'wps_person_id');
        }
        if (! $this->hasSnapshotPermission($log, $user, 'mohre_establishments.view')) {
            array_push($hidden, 'labour_card_number', 'labor_card_number', 'work_permit_number', 'person_code', 'emirates_id_number', 'visa_file_number', 'passport_number', 'wps_employee_identifier');
        }

        return $this->redactSnapshot($snapshot, $hidden);
    }

    private function redactSnapshot(array $snapshot, array $hidden): array
    {
        foreach ($snapshot as $field => $value) {
            if (in_array($field, $hidden, true)) {
                unset($snapshot[$field]);
            } elseif (is_array($value)) {
                $snapshot[$field] = $this->redactSnapshot($value, $hidden);
            }
        }
        return $snapshot;
    }

    private function employeeContext(AuditLog $log): array
    {
        if (! (new Employee)->getConnection()->getSchemaBuilder()->hasTable('employees')) {
            return [];
        }
        // Resolve both snapshots without crossing the event's company or active branch scope.
        $ids = collect([
            $log->auditable_type === Employee::class ? $log->auditable_id : null,
            data_get($log->before_json, 'employee_id'),
            data_get($log->after_json, 'employee_id'),
        ])->filter(fn ($id) => (is_int($id) || is_string($id))
            && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)
            ->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return Employee::withTrashed()
            ->where('company_id', $log->company_id)
            ->whereIn('id', $ids)
            ->with(['branch' => fn ($query) => $query->withTrashed()
                ->where('company_id', $log->company_id)->select('id', 'name')])
            ->get(['id', 'employee_code', 'display_name', 'branch_id'])
            ->map(fn (Employee $employee) => [
                'id' => $employee->id,
                'name' => $employee->display_name,
                'employee_code' => $employee->employee_code,
                // This is current directory information, not a historical snapshot of the branch.
                'branch_name' => $employee->branch?->name,
            ])->all();
    }

    private function canViewSnapshots(AuditLog $log, User $user, bool $platform): bool
    {
        $module = $this->moduleFromAction($log->action);
        if (in_array($module, ['subscription_plan', 'company_subscription', 'billing_invoice', 'client', 'wps_provider'], true)) {
            return $platform && $user->hasRole('super_admin') && $user->hasPermission('audit_logs.view');
        }

        if ($platform || ! $this->hasSnapshotPermission($log, $user, 'audit_logs.view')) {
            return false;
        }

        if (str_starts_with($log->action, 'temporary_worker')) {
            return $this->hasSnapshotPermission($log, $user, 'temporary_workers.view');
        }

        if (str_starts_with($log->action, 'payroll_') || str_starts_with($log->action, 'employee_salary_component.') || str_starts_with($log->action, 'salary_component.')) {
            return $this->hasSnapshotPermission($log, $user, 'payroll.view');
        }

        if (str_starts_with($log->action, 'employee_termination.')) {
            return $this->hasSnapshotPermission($log, $user, 'payroll.view') || $this->hasSnapshotPermission($log, $user, 'employees.view_salary');
        }

        if (in_array($module, ['wps_payroll_batch', 'wps_transfer_proof', 'wps_setting', 'company_wps_setting'], true)) {
            return $this->hasSnapshotPermission($log, $user, 'salary_transfers.view');
        }

        if (str_contains($log->action, 'salary')) {
            return $this->hasSnapshotPermission($log, $user, 'employees.view_salary');
        }

        if (str_starts_with($log->action, 'document.')) {
            return $this->hasSnapshotPermission($log, $user, 'documents.view');
        }

        if ($module === 'employee_government_profile') {
            return $this->hasSnapshotPermission($log, $user, 'mohre_establishments.view');
        }

        // Fail closed for unclassified actions; explicitly allow known non-financial HR/config events.
        return in_array($module, [
            'employee', 'employee_contract', 'employee_service_period', 'employee_government_profile',
            'employee_onboarding', 'onboarding_template', 'onboarding_case', 'onboarding_task',
            'branch', 'department', 'job_title', 'company', 'company_compliance_settings',
            'emiratisation_snapshot', 'public_holiday', 'mohre_establishment',
            'attendance', 'attendance_correction', 'attendance_correction_request',
            'leave_request', 'leave_balance', 'leave_type', 'leave_policy', 'role', 'user',
        ], true);
    }

    private function hasSnapshotPermission(AuditLog $log, User $user, string $permission): bool
    {
        if ($user->roles->contains(fn ($role) => $role->permissions->contains('slug', $permission)
            && (($role->slug === 'super_admin' && $role->pivot->scope === 'global')
                || ($role->pivot->scope === 'company' && (int) $role->pivot->company_id === (int) $log->company_id)))) {
            return true;
        }

        $ids = collect([$log->auditable_type === Employee::class ? $log->auditable_id : null,
            data_get($log->before_json, 'employee_id'), data_get($log->after_json, 'employee_id')])
            ->filter(fn ($id) => (is_string($id) || is_int($id)) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)
            ->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return false;
        }

        $employees = Employee::withTrashed()->where('company_id', $log->company_id)->whereIn('id', $ids)->get();

        return $employees->count() === $ids->count()
            && $employees->every(fn (Employee $employee) => $this->access->canAccessEmployee($user, $employee, $permission));
    }

    private function moduleFromAction(string $action): string
    {
        return str($action)->before('.')->toString();
    }

    private function company(Request $request)
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, 'audit_logs.view');

        return $this->access->ensureCompany($user);
    }
}
