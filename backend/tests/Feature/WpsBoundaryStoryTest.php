<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PayrollPeriod;
use App\Models\WpsPayrollBatch;
use Tests\Support\StoryTestCase;

class WpsBoundaryStoryTest extends StoryTestCase
{
    private function batch(): WpsPayrollBatch
    {
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'approved']);

        return WpsPayrollBatch::create(['company_id' => $this->company->id, 'payroll_period_id' => $period->id,
            'batch_number' => 'SYNTHETIC-BATCH', 'status' => 'generated', 'salary_month' => '2026-11', 'file_format' => 'sif', 'provider' => 'generic',
            'record_count' => 0, 'total_amount' => 0]);
    }

    public function test_unapproved_payroll_never_generates_a_wps_batch(): void
    {
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft']);
        $this->postJson('/api/payroll-periods/'.$period->id.'/wps-export')->assertUnprocessable();
        $this->assertDatabaseCount('wps_payroll_batches', 0);
    }

    public function test_tenant_cannot_manage_global_provider_catalog(): void
    {
        $this->postJson('/api/platform/wps-providers', ['name' => 'Forbidden', 'code' => 'FORBIDDEN'])->assertForbidden();
        $this->assertDatabaseCount('wps_providers', 0);
    }

    public function test_rejecting_proof_requires_notes_and_does_not_claim_verified_payment(): void
    {
        $batch = $this->batch();
        $proof = $batch->proofs()->create(['company_id' => $this->company->id, 'payroll_period_id' => $batch->payroll_period_id, 'proof_type' => 'bank_receipt', 'status' => 'uploaded', 'uploaded_by' => $this->actor->id]);
        $path = '/api/wps-transfer-proofs/'.$proof->id.'/verify';
        $this->postJson($path, ['status' => 'rejected'])->assertUnprocessable();
        $this->postJson($path, ['status' => 'rejected', 'notes' => 'Receipt does not match batch'])->assertOk();
        $this->assertSame('rejected', $proof->fresh()->status);
        $this->assertSame('rejected', $batch->fresh()->proof_status);
    }

    public function test_foreign_proof_cannot_be_downloaded_or_verified(): void
    {
        $batch = $this->batch();
        $other = Company::create(['name' => 'Foreign']);
        $proof = $batch->proofs()->create(['company_id' => $other->id, 'payroll_period_id' => $batch->payroll_period_id, 'proof_type' => 'bank_receipt', 'status' => 'uploaded', 'uploaded_by' => $this->actor->id]);
        $this->getJson('/api/wps-transfer-proofs/'.$proof->id.'/download')->assertForbidden();
        $this->postJson('/api/wps-transfer-proofs/'.$proof->id.'/verify', ['status' => 'verified'])->assertForbidden();
        $this->assertSame('uploaded', $proof->fresh()->status);
    }

    private function exportablePeriod(): PayrollPeriod
    {
        $this->company->update(['mohre_establishment_number' => 'MOHRE-FIXTURE', 'wps_bank_name' => 'Fixture bank',
            'wps_provider' => 'generic', 'wps_agent_code' => 'AGENT', 'wps_file_sender_id' => 'SENDER']);
        $this->employee->update(['work_permit_number' => 'WP123456', 'bank_name' => 'Fixture bank',
            'bank_iban' => 'AE070331234567890123456', 'bank_routing_code' => 'FIXTURE', 'wps_person_id' => 'PERSON1']);
        $period = PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'approved']);
        $period->payslips()->create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'gross_pay' => 9000, 'total_deductions' => 0, 'net_pay' => 9000, 'status' => 'approved']);

        return $period;
    }

    public function test_invalid_employee_iban_blocks_export_without_batch(): void
    {
        $period = $this->exportablePeriod();
        $this->employee->update(['bank_iban' => 'AE120420000000001234567']);
        $this->postJson('/api/payroll-periods/'.$period->id.'/wps-export')->assertUnprocessable()->assertJsonValidationErrors('employees');
        $this->assertDatabaseCount('wps_payroll_batches', 0);
    }

    public function test_repeated_generation_keeps_one_batch_and_submitted_batches_are_not_regenerated(): void
    {
        $period = $this->exportablePeriod();
        $path = '/api/payroll-periods/'.$period->id.'/wps-export';
        $id = $this->postJson($path)->assertCreated()->json('data.wps_payroll_batch.id');
        $this->postJson($path)->assertCreated()->assertJsonPath('data.wps_payroll_batch.id', $id);
        $this->assertDatabaseCount('wps_payroll_batches', 1);
        $this->assertDatabaseCount('wps_payroll_batch_items', 1);
        WpsPayrollBatch::findOrFail($id)->update(['status' => 'submitted']);
        $this->postJson($path)->assertUnprocessable();
        $this->assertSame('submitted', WpsPayrollBatch::findOrFail($id)->status);
    }
}
