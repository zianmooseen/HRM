<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Payroll\StorePayrollPeriodRequest;
use App\Http\Resources\PayrollPeriodResource;
use App\Http\Resources\PayslipResource;
use App\Models\EmployeeTermination;
use App\Models\MohreEstablishment;
use App\Models\PayrollPeriod;
use App\Models\WpsProvider;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\WpsComplianceService;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class PayrollPeriodController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly PayrollRunService $payroll,
        private readonly WpsComplianceService $wpsCompliance,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'payroll.view');

        $periods = $company->payrollPeriods()
            ->withCount('payslips')
            ->orderByDesc('period_start')
            ->get();

        return $this->success('Payroll periods retrieved.', [
            'payroll_periods' => PayrollPeriodResource::collection($periods),
        ]);
    }

    public function store(StorePayrollPeriodRequest $request): JsonResponse
    {
        $company = $this->company($request, 'payroll.run');
        $data = $request->validated();
        if (! empty($data['mohre_establishment_id'])) {
            MohreEstablishment::query()->where('company_id', $company->id)->findOrFail($data['mohre_establishment_id']);
        }
        if (! empty($data['wps_provider_id'])) {
            WpsProvider::query()->where('status', 'active')->findOrFail($data['wps_provider_id']);
        }

        $period = $company->payrollPeriods()->create([
            ...$data,
            'status' => 'draft',
            'wps_status' => 'not_started',
            'created_by' => $request->user()->id,
        ]);
        if (! $period->payroll_due_date) {
            $period->update(['payroll_due_date' => $this->wpsCompliance->dueDate($period)?->toDateString()]);
        }
        $this->audit->log($request, 'payroll_period.created', $period, null, $period->toArray());

        return $this->success('Payroll period created.', [
            'payroll_period' => new PayrollPeriodResource($period->loadCount('payslips')),
        ], 201);
    }

    public function show(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $company = $this->company($request, 'payroll.view');
        $this->ensureOwned($payrollPeriod, $company->id);

        return $this->success('Payroll period retrieved.', [
            'payroll_period' => new PayrollPeriodResource($payrollPeriod->loadCount('payslips')),
            'payslips' => PayslipResource::collection($payrollPeriod->payslips()->with(['employee', 'items'])->orderBy('employee_id')->get()),
        ]);
    }

    public function run(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $company = $this->company($request, 'payroll.run');
        $this->ensureOwned($payrollPeriod, $company->id);
        abort_unless($payrollPeriod->status !== 'approved', 422, 'Approved payroll periods cannot be rerun.');

        $count = $this->payroll->run($payrollPeriod, function (PayrollPeriod $lockedPeriod, array $before) use ($request): void {
            $this->audit->log($request, 'payroll_period.run', $lockedPeriod, $before, $lockedPeriod->fresh()->toArray());
        });

        return $this->success('Payroll run completed.', [
            'payroll_period' => new PayrollPeriodResource($payrollPeriod->fresh()->loadCount('payslips')),
            'payslips_created' => $count,
        ]);
    }

    public function approve(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $company = $this->company($request, 'payroll.approve');
        $this->ensureOwned($payrollPeriod, $company->id);
        $payrollPeriod->getConnection()->transaction(function () use ($request, $payrollPeriod): void {
            $payrollPeriod = $payrollPeriod->newQuery()->whereKey($payrollPeriod->id)->lockForUpdate()->firstOrFail();
            abort_unless($payrollPeriod->status === 'processed', 422, 'Only processed payroll periods can be approved.');

            // Feature flow step 3: approval locks the payroll period and marks generated payslips approved.
            $before = $payrollPeriod->toArray();
            $payrollPeriod->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'locked_at' => now(),
                'locked_by' => $request->user()->id,
            ]);
            $payrollPeriod->payslips()->update(['status' => 'approved']);
            $this->markIncludedTerminationsPaid($request, $payrollPeriod);
            $this->audit->log($request, 'payroll_period.approved', $payrollPeriod, $before, $payrollPeriod->fresh()->toArray());

        });

        return $this->success('Payroll period approved.', [
            'payroll_period' => new PayrollPeriodResource($payrollPeriod->fresh()->loadCount('payslips')),
        ]);
    }

    private function company(Request $request, string $permission)
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, $permission);

        return $this->access->ensureCompany($user);
    }

    private function ensureOwned(PayrollPeriod $period, int $companyId): void
    {
        abort_unless($period->company_id === $companyId, 403, 'You are not authorized to perform this action.');
    }

    private function markIncludedTerminationsPaid(Request $request, PayrollPeriod $payrollPeriod): void
    {
        $settlementItems = $payrollPeriod->payslips()
            ->with('items')
            ->get()
            ->flatMap(fn ($payslip) => $payslip->items)
            ->filter(fn ($item) => ($item->metadata_json['source'] ?? null) === 'employee_terminations' && isset($item->metadata_json['termination_id']))
            ->groupBy(fn ($item) => $item->metadata_json['termination_id']);

        if ($settlementItems->isEmpty()) {
            return;
        }

        $terminations = EmployeeTermination::query()
            ->where('company_id', $payrollPeriod->company_id)
            ->whereIn('id', $settlementItems->keys())
            ->orderBy('id')->lockForUpdate()->get();
        $conflict = 'The final settlement changed. Rerun this payroll period before approving it.';
        abort_unless($terminations->count() === $settlementItems->count(), 409, $conflict);
        $terminations->each(function (EmployeeTermination $termination) use ($request, $payrollPeriod, $settlementItems, $conflict): void {
            $draftAmount = $settlementItems->get($termination->id)->reduce(fn (BigDecimal $sum, $item) => $item->type === 'deduction'
                ? $sum->minus($item->amount) : $sum->plus($item->amount), BigDecimal::zero());
            $outstanding = BigDecimal::of($termination->final_settlement_amount)->minus($termination->paid_amount);
            abort_unless(in_array($termination->status, ['draft', 'partially_paid'], true)
                && $draftAmount->isEqualTo($outstanding), 409, $conflict);

            $before = $termination->toArray();
            $termination->update([
                'paid_amount' => $termination->final_settlement_amount,
                'paid_at' => $payrollPeriod->pay_date ?? now(),
                'payment_reference' => 'payroll_period:'.$payrollPeriod->id,
                'status' => 'paid',
                'paid_by' => $request->user()->id,
            ]);

            $this->audit->log($request, 'employee_termination.paid', $termination, $before, $termination->fresh()->toArray());
        });
    }
}
