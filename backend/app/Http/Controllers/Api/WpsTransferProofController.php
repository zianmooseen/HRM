<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Payroll\StoreWpsTransferProofRequest;
use App\Http\Requests\Payroll\VerifyWpsTransferProofRequest;
use App\Http\Resources\WpsTransferProofResource;
use App\Models\WpsPayrollBatch;
use App\Models\WpsTransferProof;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Payroll\WpsComplianceService;
use App\Services\Storage\PrivateFileResponse;
use App\Services\Storage\PrivateStorageCleanup;
use App\Services\Storage\PrivateUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WpsTransferProofController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly WpsComplianceService $compliance,
        private readonly PrivateUpload $uploads,
        private readonly PrivateStorageCleanup $cleanup,
        private readonly PrivateFileResponse $files,
    ) {}

    public function store(StoreWpsTransferProofRequest $request, WpsPayrollBatch $batch): JsonResponse
    {
        $company = $this->company($request, 'salary_transfers.upload_proof');
        $this->ensureOwned($batch, $company->id);
        $data = $request->validated();
        $file = $request->file('file');
        $connection = $batch->getConnection();
        $object = [];
        $hash = null;

        if ($file) {
            $hash = hash_file('sha256', $file->getRealPath());
            abort_unless(is_string($hash), 503, 'The transfer proof could not be read.');
            $object = $this->uploads->store(
                $file,
                "companies/{$company->id}/payroll/{$batch->payroll_period_id}/wps-proofs",
                $connection,
                $company->id,
                proof: true,
            );
        }

        try {
            $proof = $connection->transaction(function () use ($request, $company, $batch, $data, $file, $object, $hash): WpsTransferProof {
                [, $batch] = $this->compliance->lockPeriodAndBatch($batch, $company->id);
                $proof = $batch->proofs()->create([
                    'company_id' => $company->id,
                    'wps_payroll_batch_id' => $batch->id,
                    'payroll_period_id' => $batch->payroll_period_id,
                    'wps_provider_id' => $batch->wps_provider_id,
                    'proof_type' => $data['proof_type'],
                    'provider_reference' => $data['provider_reference'] ?? null,
                    'transaction_reference' => $data['transaction_reference'] ?? null,
                    ...$object,
                    'original_file_name' => $file?->getClientOriginalName(),
                    'size_bytes' => $file?->getSize(),
                    'proof_file_hash' => $hash,
                    'uploaded_by' => $request->user()->id,
                    'status' => 'uploaded',
                    'notes' => $data['notes'] ?? null,
                ]);
                $batch->update([
                    'proof_status' => $this->compliance->proofStatus($batch),
                    'provider_reference' => $data['provider_reference'] ?? $batch->provider_reference,
                ]);
                $this->audit->log($request, 'wps_transfer_proof.uploaded', $proof, null, $proof->toArray());

                return $proof;
            });
        } catch (\Throwable $exception) {
            if ($object !== []) {
                $this->cleanup->discardUpload($connection, $company->id, $object['disk'], $object['path']);
            }
            throw $exception;
        }

        return $this->success('WPS transfer proof saved.', [
            'wps_transfer_proof' => new WpsTransferProofResource($proof),
        ], 201);
    }

    public function verify(
        VerifyWpsTransferProofRequest $request,
        WpsTransferProof $proof,
    ): JsonResponse {
        $company = $this->company($request, 'salary_transfers.verify_proof');
        abort_unless($proof->company_id === $company->id, 403, 'You are not authorized to perform this action.');
        $data = $request->validated();

        $proof = $proof->getConnection()->transaction(function () use ($request, $proof, $company, $data): WpsTransferProof {
            $boundBatch = $proof->batch()->where('company_id', $company->id)->firstOrFail();
            [, $batch] = $this->compliance->lockPeriodAndBatch($boundBatch, $company->id);
            $proof = $batch->proofs()->where('company_id', $company->id)->where('payroll_period_id', $batch->payroll_period_id)
                ->lockForUpdate()->findOrFail($proof->id);

            $sameStatus = $proof->status === $data['status'];
            abort_unless($sameStatus || in_array($proof->status, ['uploaded', 'needs_review'], true), 409, 'This transfer proof has already been reviewed.');
            if ($data['status'] === 'verified') {
                try {
                    $valid = $proof->disk || $proof->path
                        ? $proof->disk && $proof->path && Storage::disk($proof->disk)->exists($proof->path)
                        : filled($proof->provider_reference) || filled($proof->transaction_reference);
                } catch (\Throwable $error) {
                    report($error);
                    abort(503, 'Private storage is unavailable. Try verifying this proof again later.');
                }
                abort_unless($valid, 409, 'A transfer proof file or external reference is required to verify this proof.');
            }
            if ($sameStatus) {
                return $proof;
            }

            $before = $proof->toArray();
            $proof->update([
                'status' => $data['status'],
                'notes' => $data['notes'] ?? $proof->notes,
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
            ]);
            $batch->update(['proof_status' => $this->compliance->proofStatus($batch)]);
            $this->audit->log($request, 'wps_transfer_proof.verified', $proof, $before, $proof->toArray());

            return $proof;
        });

        return $this->success('WPS transfer proof reviewed.', [
            'wps_transfer_proof' => new WpsTransferProofResource($proof),
        ]);
    }

    public function download(Request $request, WpsTransferProof $proof): StreamedResponse
    {
        $company = $this->company($request, 'salary_transfers.view');
        abort_unless($proof->company_id === $company->id, 403, 'You are not authorized to perform this action.');
        abort_unless($proof->disk && $proof->path, 404);
        $response = $this->files->make($proof->disk, $proof->path, $proof->original_file_name, $proof->mime_type);

        $this->audit->log($request, 'wps_transfer_proof.downloaded', $proof);

        return $response;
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
