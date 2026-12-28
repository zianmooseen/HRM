<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Leave\ApproveLeaveRequestRequest;
use App\Http\Requests\Leave\CalculateLeaveDaysRequest;
use App\Http\Requests\Leave\RejectLeaveRequestRequest;
use App\Http\Requests\Leave\StoreLeaveRequestRequest;
use App\Http\Requests\Leave\UpdateLeaveRequestRequest;
use App\Http\Resources\LeavePayCalculationItemResource;
use App\Http\Resources\LeaveRequestResource;
use App\Models\Document;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Auth\OrganizationContext;
use App\Services\Leave\LeaveBalanceService;
use App\Services\Leave\LeaveDayCalculator;
use App\Services\Leave\SickLeavePayService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveRequestController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly LeaveDayCalculator $dayCalculator,
        private readonly LeaveBalanceService $balances,
        private readonly SickLeavePayService $sickLeavePay,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'leave.view');
        $selfEmployeeId = $this->selfEmployeeId($request);

        $leaveRequests = $company->leaveRequests()
            ->with(['employee', 'leaveType', 'statusEvents'])
            ->whereHas('employee', fn ($query) => $this->access->scopeEmployees($query, $request->user(), 'leave.view'))
            ->when($selfEmployeeId, fn ($query, $employeeId) => $query->where('employee_id', $employeeId))
            ->when($request->query('employee_id'), fn ($query, $employeeId) => $query->where('employee_id', $employeeId))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();

        return $this->success('Leave requests retrieved.', [
            'leave_requests' => LeaveRequestResource::collection($leaveRequests),
        ]);
    }

    public function store(StoreLeaveRequestRequest $request): JsonResponse
    {
        $company = $this->company($request, 'leave.create');
        $data = $request->validated();
        $this->ensureSelfEmployee($request, (int) $data['employee_id']);
        $employee = $this->ensureEmployeeOwned((int) $data['employee_id'], $company->id);
        $this->ensureLeaveAllowedForEmployee($employee, $data['start_date'], $data['end_date']);
        abort_unless($this->access->canAccessEmployee($request->user(), $employee, 'leave.create'), 403);
        $leaveType = $this->ensureLeaveTypeVisible((int) $data['leave_type_id'], $company->id);
        $this->ensureMedicalCertificateOwned($data, $company->id);
        $days = $this->dayCalculator->calculate($data['start_date'], $data['end_date'], $company, $employee, $leaveType);

        $leaveRequest = DB::transaction(function () use ($request, $company, $data, $days): LeaveRequest {
            // Serialize requests for the employee before reserving any balance.
            Employee::whereKey($data['employee_id'])->lockForUpdate()->firstOrFail();
            $this->ensureNoOverlap($company->id, (int) $data['employee_id'], $data);
            // Feature flow step 1: submitted leave starts as pending and immediately reserves balance days.
            $leaveRequest = $company->leaveRequests()->create([
                ...$data,
                ...$days,
                'status' => 'pending',
                'requested_by' => $request->user()->id,
            ]);

            $this->balances->addPending($leaveRequest);
            $this->recordStatusEvent($leaveRequest, 'pending', $request->user()->id, 'Leave request submitted.');
            $this->audit->log($request, 'leave_request.created', $leaveRequest, null, $leaveRequest->toArray());

            return $leaveRequest;
        });

        return $this->success('Leave request created.', [
            'leave_request' => new LeaveRequestResource($leaveRequest->load(['employee', 'leaveType', 'payCalculationItems', 'statusEvents'])),
        ], 201);
    }

    public function update(UpdateLeaveRequestRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $company = $this->company($request, 'leave.view');
        $data = $request->safe()->except('employee_id') + ['reason' => null, 'medical_certificate_document_id' => null];

        $locked = $leaveRequest->getConnection()->transaction(function () use ($request, $leaveRequest, $company, $data): LeaveRequest {
            $leave = $this->lockOwnedRequest($leaveRequest, $company->id);
            $employee = $leave->employee;
            $user = $request->user();
            $approved = $leave->status === 'approved';
            if ($approved) {
                abort_unless($user->hasRole('company_admin') || $user->hasRole('super_admin'), 403);
                abort_unless($this->access->canAccessEmployee($user, $employee, 'leave.approve'), 404);
                $today = CarbonImmutable::today($company->timezone)->toDateString();
                abort_unless($leave->start_date->toDateString() > $today && $data['start_date'] > $today, 409, 'Only upcoming approved leave can be changed.');
                $this->ensurePayrollAllowsAmendment($leave, $data);
            } else {
                $this->ensureEmployeeOwnsPendingRequest($request, $leave);
            }

            $this->ensureLeaveAllowedForEmployee($employee, $data['start_date'], $data['end_date']);
            $type = $this->ensureLeaveTypeVisible((int) $data['leave_type_id'], $company->id);
            $this->ensureMedicalCertificateOwned([...$data, 'employee_id' => $employee->id], $company->id);
            $this->ensureNoOverlap($company->id, $employee->id, $data, $leave->id);
            $days = $this->dayCalculator->calculate($data['start_date'], $data['end_date'], $company, $employee, $type);
            $before = $leave->toArray();

            if ($approved) {
                $this->balances->releaseApproved($leave);
            } else {
                $this->balances->reject($leave);
            }
            $leave->update([...$data, ...$days]);
            $this->balances->addPending($leave);
            if ($approved) {
                $this->ensureAvailableBalance($leave);
                $this->balances->approve($leave);
                $leave->payCalculationItems()->delete();
                if ($type->code === 'sick_leave') {
                    $this->sickLeavePay->storeForApprovedRequest($leave->fresh()->load(['employee', 'leaveType']));
                }
            }
            $this->recordStatusEvent($leave, $leave->status, $user->id, 'Leave request amended.');
            $this->audit->log($request, 'leave_request.amended', $leave, $before, $leave->toArray());

            return $leave;
        });

        return $this->success('Leave request updated.', [
            'leave_request' => new LeaveRequestResource($locked->load(['employee', 'leaveType', 'payCalculationItems', 'statusEvents'])),
        ]);
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $company = $this->company($request, 'leave.create');
        $locked = $leaveRequest->getConnection()->transaction(function () use ($request, $leaveRequest, $company): LeaveRequest {
            $leave = $this->lockOwnedRequest($leaveRequest, $company->id);
            $this->ensureEmployeeOwnsPendingRequest($request, $leave);
            $before = $leave->toArray();
            $this->balances->reject($leave);
            $leave->update(['status' => 'cancelled']);
            $this->recordStatusEvent($leave, 'cancelled', $request->user()->id, 'Leave request cancelled by employee.');
            $this->audit->log($request, 'leave_request.cancelled', $leave, $before, $leave->toArray());

            return $leave;
        });

        return $this->success('Leave request cancelled.', [
            'leave_request' => new LeaveRequestResource($locked->load(['employee', 'leaveType', 'statusEvents'])),
        ]);
    }

    public function dayCount(CalculateLeaveDaysRequest $request): JsonResponse
    {
        $company = $this->company($request, 'leave.view');
        $data = $request->validated();
        $this->ensureSelfEmployee($request, (int) $data['employee_id']);
        $employee = $this->ensureEmployeeOwned((int) $data['employee_id'], $company->id);
        abort_unless($this->access->canAccessEmployee($request->user(), $employee, 'leave.view'), 404);
        $this->ensureLeaveAllowedForEmployee($employee, $data['start_date'], $data['end_date']);
        $leaveType = $this->ensureLeaveTypeVisible((int) $data['leave_type_id'], $company->id);

        return $this->success('Leave days calculated.', [
            'calculation' => $this->dayCalculator->calculate($data['start_date'], $data['end_date'], $company, $employee, $leaveType),
        ]);
    }

    public function show(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $company = $this->company($request, 'leave.view');
        $this->ensureOwned($leaveRequest, $company->id);
        $this->ensureSelfEmployee($request, $leaveRequest->employee_id);
        abort_unless($leaveRequest->employee && $this->access->canAccessEmployee($request->user(), $leaveRequest->employee, 'leave.view'), 404, 'Leave request not found.');

        return $this->success('Leave request retrieved.', [
            'leave_request' => new LeaveRequestResource($leaveRequest->load(['employee', 'leaveType', 'payCalculationItems', 'statusEvents'])),
        ]);
    }

    public function approve(ApproveLeaveRequestRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $leaveRequest->getConnection()->transaction(function () use ($request, $leaveRequest): void {
            $leaveRequest = $this->lockedPendingRequest($request, $leaveRequest, 'leave.approve');
            // Feature flow step 2: approval moves reserved days into used days for payroll/reporting.
            $before = $leaveRequest->toArray();
            $this->ensureAvailableBalance($leaveRequest);

            $leaveRequest->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'approval_note' => $request->validated('approval_note'),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);
            $this->recordStatusEvent($leaveRequest->fresh(), 'approved', $request->user()->id, $request->validated('approval_note'));
            if ($leaveRequest->leaveType()->where('code', 'sick_leave')->exists()) {
                $this->sickLeavePay->storeForApprovedRequest($leaveRequest->fresh()->load(['employee', 'leaveType']));
            }
            $this->balances->approve($leaveRequest->fresh());
            $this->audit->log($request, 'leave_request.approved', $leaveRequest, $before, $leaveRequest->fresh()->toArray());
        });

        return $this->success('Leave request approved.', [
            'leave_request' => new LeaveRequestResource($leaveRequest->fresh()->load(['employee', 'leaveType', 'payCalculationItems', 'statusEvents'])),
        ]);
    }

    public function sickPay(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $company = $this->company($request, 'leave.view');
        $this->ensureOwned($leaveRequest, $company->id);
        $this->ensureSelfEmployee($request, $leaveRequest->employee_id);
        abort_unless($leaveRequest->employee && $this->access->canAccessEmployee($request->user(), $leaveRequest->employee, 'leave.view'), 404, 'Leave request not found.');

        return $this->success('Sick leave pay calculated.', [
            'calculation' => $this->sickLeavePay->calculate($leaveRequest),
            'stored_items' => LeavePayCalculationItemResource::collection($leaveRequest->payCalculationItems()->get()),
        ]);
    }

    public function reject(RejectLeaveRequestRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $leaveRequest->getConnection()->transaction(function () use ($request, $leaveRequest): void {
            $leaveRequest = $this->lockedPendingRequest($request, $leaveRequest, 'leave.reject');
            // Feature flow step 3: rejection releases pending balance and stores the reason.
            $before = $leaveRequest->toArray();
            $leaveRequest->update([
                'status' => 'rejected',
                'rejected_by' => $request->user()->id,
                'rejected_at' => now(),
                'approval_note' => null,
                'rejection_reason' => $request->validated('rejection_reason'),
            ]);
            $this->recordStatusEvent($leaveRequest->fresh(), 'rejected', $request->user()->id, $request->validated('rejection_reason'));
            $this->balances->reject($leaveRequest->fresh());
            $this->audit->log($request, 'leave_request.rejected', $leaveRequest, $before, $leaveRequest->fresh()->toArray());
        });

        return $this->success('Leave request rejected.', [
            'leave_request' => new LeaveRequestResource($leaveRequest->fresh()->load(['employee', 'leaveType', 'statusEvents'])),
        ]);
    }

    private function lockedPendingRequest(Request $request, LeaveRequest $leave, string $permission): LeaveRequest
    {
        // Match submission and entitlement writers: employee, request, then balance years.
        $request->user()->load('roles.permissions');
        $company = $this->company($request, $permission);
        $locked = $this->lockOwnedRequest($leave, $company->id);
        $request->user()->load('roles.permissions');
        $this->access->ensurePermission($request->user(), $permission);
        abort_unless($locked->employee && $this->access->canAccessEmployee($request->user(), $locked->employee, $permission), 404, 'Leave request not found.');
        abort_unless($locked->status === 'pending', 422, 'Only pending leave requests can be decided.');

        return $locked;
    }

    private function lockOwnedRequest(LeaveRequest $leave, int $companyId): LeaveRequest
    {
        $employee = Employee::whereKey($leave->employee_id)->where('company_id', $companyId)
            ->when(OrganizationContext::current()?->branchId, fn ($query, $branch) => $query->where('branch_id', $branch))
            ->lockForUpdate()->firstOrFail();
        $locked = $leave->newQuery()->whereKey($leave->id)->where('employee_id', $employee->id)->lockForUpdate()->firstOrFail();
        $this->ensureOwned($locked, $companyId);

        return $locked->setRelation('employee', $employee);
    }

    private function ensureEmployeeOwnsPendingRequest(Request $request, LeaveRequest $leave): void
    {
        $user = $request->user();
        abort_unless((int) $leave->employee->user_id === (int) $user->id
            && $this->access->canAccessEmployee($user, $leave->employee, 'leave.create'), 403);
        abort_unless($leave->status === 'pending', 409, 'Only pending leave can be edited or cancelled by the employee.');
    }

    private function ensureNoOverlap(int $companyId, int $employeeId, array $data, ?int $except = null): void
    {
        if (LeaveRequest::where('company_id', $companyId)->where('employee_id', $employeeId)
            ->when($except, fn ($query) => $query->whereKeyNot($except))
            ->whereIn('status', ['pending', 'approved'])->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])->exists()) {
            throw ValidationException::withMessages(['start_date' => ['Leave overlaps an existing pending or approved request.']]);
        }
    }

    private function ensureAvailableBalance(LeaveRequest $leave): void
    {
        $available = $this->balances->availableDaysBeforeApproval($leave);
        if ($this->balances->hasConfiguredEntitlement($leave) && $available < (float) $leave->working_days) {
            throw ValidationException::withMessages([
                'leave_balance' => ['Leave request exceeds the employee available leave balance.'],
            ]);
        }
    }

    private function ensurePayrollAllowsAmendment(LeaveRequest $leave, array $data): void
    {
        $periods = PayrollPeriod::where('company_id', $leave->company_id)
            ->where(fn ($query) => $query
                ->where(fn ($old) => $old->whereDate('period_start', '<=', $leave->end_date->toDateString())
                    ->whereDate('period_end', '>=', $leave->start_date->toDateString()))
                ->orWhere(fn ($new) => $new->whereDate('period_start', '<=', $data['end_date'])
                    ->whereDate('period_end', '>=', $data['start_date'])))
            ->orderBy('id')->lockForUpdate()->get();
        abort_if($periods->contains(fn (PayrollPeriod $period) => $period->status !== 'draft' || $period->locked_at)
            || $leave->payCalculationItems()->whereNotNull('payroll_period_id')->exists(), 409,
            'Payroll has already been generated for these dates.');
    }

    private function recordStatusEvent(LeaveRequest $leaveRequest, string $status, ?int $actorUserId, ?string $note = null): void
    {
        // Feature flow step 4: every leave status transition is kept as an approval timeline event.
        $leaveRequest->statusEvents()->create([
            'company_id' => $leaveRequest->company_id,
            'status' => $status,
            'actor_user_id' => $actorUserId,
            'note' => $note,
        ]);
    }

    private function company(Request $request, string $permission)
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, $permission);

        return $this->access->ensureCompany($user);
    }

    private function ensureOwned(LeaveRequest $leaveRequest, int $companyId): void
    {
        abort_unless($leaveRequest->company_id === $companyId, 403, 'You are not authorized to perform this action.');
    }

    private function selfEmployeeId(Request $request): ?int
    {
        $user = $request->user()->loadMissing('roles.permissions', 'employeeRecord');

        if (! $this->access->isSelfService($user)) {
            return null;
        }

        $employee = $this->access->employeeFor($user);
        abort_unless($employee, 403, 'No employee record is linked to this account.');

        return $employee->id;
    }

    private function ensureSelfEmployee(Request $request, int $employeeId): void
    {
        $selfEmployeeId = $this->selfEmployeeId($request);

        if ($selfEmployeeId === null) {
            return;
        }

        abort_unless($selfEmployeeId === $employeeId, 403, 'You are not authorized to perform this action.');
    }

    private function ensureEmployeeOwned(int $employeeId, int $companyId): Employee
    {
        $employee = Employee::query()->whereKey($employeeId)->where('company_id', $companyId)->first();

        abort_unless($employee, 422, 'Selected employee is invalid.');

        return $employee;
    }

    private function ensureLeaveAllowedForEmployee(Employee $employee, string $startDate, string $endDate): void
    {
        if ($employee->status !== 'terminated') {
            return;
        }

        if (
            ! $employee->contract_end_date
            || $employee->contract_end_date->lt($startDate)
            || $employee->contract_end_date->lt($endDate)
        ) {
            throw ValidationException::withMessages([
                'start_date' => ['Leave cannot be requested after the employee termination date.'],
            ]);
        }
    }

    private function ensureMedicalCertificateOwned(array $data, int $companyId): void
    {
        if (! ($data['medical_certificate_document_id'] ?? null)) {
            return;
        }

        $exists = Document::query()
            ->whereKey($data['medical_certificate_document_id'])
            ->where('company_id', $companyId)
            ->where('employee_id', $data['employee_id'])
            ->where('document_type', 'medical_certificate')
            ->exists();

        abort_unless($exists, 422, 'Selected medical certificate is invalid.');
    }

    private function ensureLeaveTypeVisible(int $leaveTypeId, int $companyId): LeaveType
    {
        $leaveType = LeaveType::query()
            ->whereKey($leaveTypeId)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $companyId))
            ->first();

        abort_unless(
            $leaveType,
            422,
            'Selected leave type is invalid.',
        );

        return $leaveType;
    }
}
