<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Payroll\UpdateWpsPayrollBatchStatusRequest;
use App\Http\Resources\WpsPayrollBatchResource;
use App\Models\PayrollPeriod;
use App\Models\WpsPayrollBatch;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Payroll\WpsPayrollExportService;
use App\Services\Payroll\WpsComplianceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class WpsPayrollBatchController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly WpsPayrollExportService $exports,
        private readonly WpsComplianceService $compliance,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'salary_transfers.view');

        $batches = $company->wpsPayrollBatches()
            ->with(['payrollPeriod', 'mohreEstablishment', 'wpsProvider', 'proofs'])
            ->when($request->query('payroll_period_id'), fn ($query, $periodId) => $query->where('payroll_period_id', $periodId))
            ->orderByDesc('generated_at')
            ->get();

        return $this->success('WPS payroll batches retrieved.', [
            'wps_payroll_batches' => WpsPayrollBatchResource::collection($batches),
        ]);
    }

    public function show(Request $request, WpsPayrollBatch $batch): JsonResponse
    {
        $company = $this->company($request, 'salary_transfers.view');
        $this->ensureOwned($batch, $company->id);

        return $this->success('WPS payroll batch retrieved.', [
            'wps_payroll_batch' => new WpsPayrollBatchResource($batch->load(['payrollPeriod', 'items', 'mohreEstablishment', 'wpsProvider', 'proofs'])),
        ]);
    }

    public function generate(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $company = $this->company($request, 'salary_transfers.generate');
        abort_unless($payrollPeriod->company_id === $company->id, 403, 'You are not authorized to perform this action.');

        // Feature flow step 1: WPS export starts only after payroll approval, preserving the payroll audit trail.
        $batch = $this->exports->generate($payrollPeriod, $request->user()->id, function (WpsPayrollBatch $batch) use ($request): void {
            $this->audit->log($request, 'wps_payroll_batch.generated', $batch, null, $batch->toArray());
        });

        return $this->success('WPS payroll batch generated.', [
            'wps_payroll_batch' => new WpsPayrollBatchResource($batch->load(['payrollPeriod', 'items', 'mohreEstablishment', 'wpsProvider', 'proofs'])),
        ], 201);
    }

    public function updateStatus(UpdateWpsPayrollBatchStatusRequest $request, WpsPayrollBatch $batch): JsonResponse
    {
        $permission = $request->input('status') === 'manual_override'
            ? 'salary_transfers.manual_override'
            : 'salary_transfers.update_status';
        $company = $this->company($request, $permission);
        $this->ensureOwned($batch, $company->id);

        $data = $request->validated();

        $batch = $batch->getConnection()->transaction(function () use ($request, $batch, $company, $data): WpsPayrollBatch {
            [$period, $locked] = $this->compliance->lockPeriodAndBatch($batch, $company->id);
            $before = $locked->toArray();
            $transition = $this->compliance->transition($locked, $data['status'], $data['manual_override_reason'] ?? null);

            // Feature flow step 2: status tracking mirrors the external WPS submission lifecycle without calling MoHRE directly.
            $locked->update([
                ...$transition,
                'rejection_reason' => $data['status'] === 'rejected' ? ($data['rejection_reason'] ?? null) : null,
                'failure_reason' => $data['status'] === 'failed' ? ($data['failure_reason'] ?? null) : null,
                'bank_reference' => $data['bank_reference'] ?? $locked->bank_reference,
                'provider_reference' => $data['provider_reference'] ?? $locked->provider_reference,
                'response_filename' => $data['response_filename'] ?? $locked->response_filename,
                'response_details_json' => $data['response_details'] ?? $locked->response_details_json,
                'status_updated_by' => $request->user()->id,
            ]);
            $period->update([
                'wps_status' => match ($data['status']) {
                    'generated' => 'file_generated',
                    'submitted' => 'submitted_to_provider',
                    'accepted' => 'accepted_by_provider',
                    'rejected' => 'rejected_by_provider',
                    default => $data['status'],
                },
                'locked_at' => in_array($data['status'], ['accepted', 'paid', 'manual_override'], true) ? now() : $period->locked_at,
                'locked_by' => in_array($data['status'], ['accepted', 'paid', 'manual_override'], true) ? $request->user()->id : $period->locked_by,
            ]);
            $this->audit->log($request, 'wps_payroll_batch.status_updated', $locked, $before, $locked->fresh()->toArray());

            return $locked->fresh(['payrollPeriod', 'items', 'mohreEstablishment', 'wpsProvider', 'proofs']);
        });

        return $this->success('WPS payroll batch status updated.', [
            'wps_payroll_batch' => new WpsPayrollBatchResource($batch),
        ]);
    }

    public function download(Request $request, WpsPayrollBatch $batch)
    {
        $company = $this->company($request, 'salary_transfers.view');
        $this->ensureOwned($batch, $company->id);

        $extension = $batch->file_format === 'sif' ? 'sif' : 'txt';

        return response($batch->file_content ?? '', 200, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => 'attachment; filename="'.$batch->batch_number.'.'.$extension.'"',
        ]);
    }

    private function company(Request $request, string $permission)
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, $permission);

        return $this->access->ensureCompany($user);
    }

    private function ensureOwned(WpsPayrollBatch $batch, int $companyId): void
    {
        abort_unless($batch->company_id === $companyId, 403, 'You are not authorized to perform this action.');
    }
}
