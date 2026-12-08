<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CompanyComplianceSetting;
use App\Models\Department;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeSalaryComponent;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\SubscriptionPlan;
use App\Models\WpsPayrollBatch;
use App\Services\Compliance\EmiratisationComplianceService;
use App\Services\Leave\AnnualLeaveAccrualService;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\WpsComplianceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

/** Remaining baseline checks. Expected values are literal independent fixtures. */
class QaCompletionTest extends StoryTestCase
{
    private function period(array $extra = []): PayrollPeriod
    {
        return PayrollPeriod::create(['company_id' => $this->company->id, 'period_start' => '2026-11-01',
            'period_end' => '2026-11-30', 'status' => 'draft', ...$extra]);
    }

    private function correction(array $extra = []): array
    {
        return ['employee_id' => $this->employee->id, 'date' => '2026-11-10', 'correction_type' => 'wrong_time',
            'requested_check_in' => '09:00', 'requested_check_out' => '18:00', 'requested_status' => 'present',
            'reason' => 'Synthetic completion correction', ...$extra];
    }

    public function test_cor_005_duplicate_pending_correction_is_rejected(): void
    {
        $this->postJson('/api/attendance-correction-requests', $this->correction())->assertCreated();
        $this->postJson('/api/attendance-correction-requests', $this->correction())->assertUnprocessable();
        $this->assertDatabaseCount('attendance_correction_requests', 1);
    }

    public function test_cor_006_correction_cannot_target_a_different_record_date(): void
    {
        $record = AttendanceRecord::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'date' => '2026-11-09', 'check_in' => '09:00', 'check_out' => '18:00', 'status' => 'present', 'source' => 'manual']);
        $this->postJson('/api/attendance-correction-requests', $this->correction(['attendance_record_id' => $record->id]))->assertUnprocessable();
        $this->assertDatabaseCount('attendance_correction_requests', 0);
    }

    public function test_cor_007_outside_department_manager_cannot_approve_correction(): void
    {
        $id = $this->postJson('/api/attendance-correction-requests', $this->correction())->assertCreated()->json('data.attendance_correction_request.id');
        $department = Department::create(['company_id' => $this->company->id, 'name' => 'Outside', 'code' => 'OUT', 'status' => 'active']);
        $this->signIn('department_manager', 'department', ['department_id' => $department->id]);
        $response = $this->postJson('/api/attendance-correction-requests/'.$id.'/approve');
        $state = AttendanceCorrectionRequest::findOrFail($id)->status;
        $this->assertContains($response->status(), [403, 404], 'Outside-scope correction persisted state: '.$state);
        $this->assertSame('pending', $state);
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_doc_012_persistence_failure_after_upload_leaves_no_untracked_orphan(): void
    {
        Storage::fake('local');
        config(['app.debug' => false]);
        $event = 'eloquent.creating: '.Document::class;
        Event::listen($event, function () {
            throw new \RuntimeException('QA controlled document persistence failure');
        });
        try {
            $this->post('/api/documents', ['employee_id' => $this->employee->id, 'document_type' => 'medical_certificate',
                'file' => UploadedFile::fake()->create('qa.pdf', 2, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(500);
            $this->assertDatabaseCount('documents', 0);
            $this->assertSame([], Storage::disk('local')->allFiles(), 'File persisted before failed metadata write, without a cleanup record.');
        } finally {
            Event::forget($event);
        }
    }

    public function test_onb_007_document_is_linked_to_the_correct_onboarding_employee(): void
    {
        Storage::fake('local');
        $this->employee->update(['status' => 'onboarding']);
        $id = $this->post('/api/documents', ['employee_id' => $this->employee->id, 'document_type' => 'passport',
            'file' => UploadedFile::fake()->create('qa-onboarding.pdf', 2, 'application/pdf')])->assertCreated()->json('data.document.id');
        $document = Document::findOrFail($id);
        $this->assertSame($this->employee->id, $document->employee_id);
        $this->assertSame($this->company->id, $document->company_id);
        Storage::disk('local')->assertExists($document->path);
        $this->getJson('/api/documents?employee_id='.$this->employee->id)->assertJsonPath('data.documents.0.id', $id);
    }

    public function test_pol_010_unlawful_company_policy_override_is_rejected(): void
    {
        $this->getJson('/api/compliance/settings')->assertOk();
        $before = CompanyComplianceSetting::firstOrFail()->toArray();
        $response = $this->putJson('/api/compliance/settings', ['payroll_day_divisor' => 'calendar_30',
            'annual_leave_accrual_method' => 'monthly', 'sick_leave_notification_days' => 3,
            'annual_leave_full_year_days' => 5, 'sick_leave_full_pay_days' => 0]);
        // An unrecognized override must not silently change the statutory defaults.
        $this->assertContains($response->status(), [200, 422]);
        $this->assertNotEquals(5, json_decode(DB::table('legal_rule_items')->where('rule_key', 'annual_leave.full_year_days')->value('value_json'), true));
        $this->assertSame($before['legal_rule_set_id'], CompanyComplianceSetting::firstOrFail()->legal_rule_set_id);
        $this->employee->update(['hire_date' => '2024-01-01']);
        $this->assertSame(30.0, app(AnnualLeaveAccrualService::class)->entitlementDays($this->employee->fresh(), CarbonImmutable::parse('2026-11-14')));
    }

    public function test_pol_020_approved_unpaid_leave_is_deducted_from_payroll(): void
    {
        $payload = $this->leavePayload(['leave_type_id' => LeaveType::where('code', 'unpaid_leave')->value('id'),
            'start_date' => '2026-11-16', 'end_date' => '2026-11-16']);
        $id = $this->postJson('/api/leave-requests', $payload)->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertOk();
        $result = app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $this->period());
        $this->assertSame('8700.00', number_format($result['net_pay'], 2, '.', ''), '9000 minus one calendar_30 unpaid day (300).');
    }

    public function test_pay_004_mid_month_termination_salary_is_prorated(): void
    {
        $this->getJson('/api/compliance/settings')->assertOk();
        $this->employee->update(['hire_date' => '2026-01-01', 'basic_salary' => '9000.00']);
        $this->postJson('/api/employees/'.$this->employee->id.'/termination', ['termination_date' => '2026-04-15',
            'last_working_date' => '2026-04-15', 'termination_type' => 'contract_end'])->assertCreated();
        $p = $this->period(['period_start' => '2026-04-01', 'period_end' => '2026-04-30']);
        $result = app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $p);
        $this->assertSame('4500.00', number_format($result['net_pay'], 2, '.', ''), 'Fifteen employed April days; under one year, so no gratuity.');
    }

    public function test_pay_006_paid_annual_leave_preserves_full_salary(): void
    {
        $id = $this->postJson('/api/leave-requests', $this->leavePayload(['start_date' => '2026-11-16', 'end_date' => '2026-11-17']))->assertCreated()->json('data.leave_request.id');
        $this->postJson('/api/leave-requests/'.$id.'/approve')->assertOk();
        $result = app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $this->period());
        $this->assertSame('9000.00', number_format($result['net_pay'], 2, '.', ''));
        $this->assertSame('0.00', number_format($result['total_deductions'], 2, '.', ''));
    }

    public function test_pay_013_approved_nonrecurring_bonus_is_included_only_in_its_period(): void
    {
        $component = SalaryComponent::create(['company_id' => $this->company->id, 'code' => 'QA-BONUS',
            'name' => 'QA one-off bonus', 'type' => 'earning', 'is_recurring' => false, 'status' => 'active']);
        EmployeeSalaryComponent::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'salary_component_id' => $component->id, 'amount' => '500.00', 'effective_from' => '2026-11-01', 'effective_to' => '2026-11-30', 'status' => 'active']);
        $result = app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $this->period());
        $this->assertSame('9500.00', number_format($result['net_pay'], 2, '.', ''), 'Active company-admin approved assignment of AED 500.');
    }

    public function test_pay_017_valid_zero_salary_has_zero_pay_without_fabricated_items(): void
    {
        $this->employee->update(['basic_salary' => '0.00']);
        $p = $this->period();
        $this->postJson('/api/payroll-periods/'.$p->id.'/run')->assertOk();
        $slip = $p->payslips()->firstOrFail();
        $this->assertSame('0.00', $slip->net_pay);
        $this->assertSame(0, $slip->items()->count());
    }

    public function test_pay_030_december_payroll_dates_and_january_pay_date_round_trip(): void
    {
        $id = $this->postJson('/api/payroll-periods', ['period_start' => '2026-12-01', 'period_end' => '2026-12-31',
            'pay_date' => '2027-01-01'])->assertCreated()->json('data.payroll_period.id');
        $this->postJson('/api/payroll-periods/'.$id.'/run')->assertOk();
        $this->getJson('/api/payroll-periods/'.$id)->assertOk()->assertJsonPath('data.payroll_period.period_start', '2026-12-01')
            ->assertJsonPath('data.payroll_period.period_end', '2026-12-31')->assertJsonPath('data.payroll_period.pay_date', '2027-01-01')
            ->assertJsonPath('data.payslips.0.net_pay', '9000.00');
    }

    public function test_wps_003_configured_due_date_is_displayed_and_explicit_override_wins(): void
    {
        $p = $this->period(['pay_date' => '2026-12-05', 'payroll_due_date' => '2026-12-07']);
        $this->assertSame('2026-12-07', app(WpsComplianceService::class)->dueDate($p)->toDateString());
        $this->getJson('/api/payroll-periods/'.$p->id)->assertOk()->assertJsonPath('data.payroll_period.payroll_due_date', '2026-12-07');
    }

    private function wpsPeriod(): PayrollPeriod
    {
        $this->company->update(['wps_bank_name' => 'QA Bank', 'mohre_establishment_number' => 'QA-123', 'wps_agent_code' => 'QA-AGENT', 'wps_file_sender_id' => 'QA-SENDER']);
        $this->employee->update(['work_permit_number' => 'QA-WP', 'bank_iban' => 'AE070331234567890123456', 'bank_routing_code' => 'DEMOAEAD', 'wps_person_id' => 'QA-PERSON']);
        $p = $this->period(['status' => 'approved']);
        Payslip::create(['company_id' => $this->company->id, 'payroll_period_id' => $p->id, 'employee_id' => $this->employee->id,
            'gross_pay' => '9000.00', 'net_pay' => '9000.00', 'status' => 'approved']);

        return $p;
    }

    public function test_wps_007_duplicate_employee_payslip_never_enters_export_twice(): void
    {
        $p = $this->wpsPeriod();
        $duplicateRejected = false;
        try {
            DB::transaction(fn () => Payslip::create(['company_id' => $this->company->id, 'payroll_period_id' => $p->id,
                'employee_id' => $this->employee->id, 'gross_pay' => '9000.00', 'net_pay' => '9000.00', 'status' => 'approved']));
        } catch (QueryException $exception) {
            $duplicateRejected = $exception->getCode() === '23505';
        }
        $response = $this->postJson('/api/payroll-periods/'.$p->id.'/wps-export');
        $this->assertTrue($duplicateRejected || $response->status() === 422 || $response->json('data.wps_payroll_batch.record_count') === 1,
            'Duplicate employee slips must be constrained or rejected/deduplicated by export. HTTP '.$response->status().' records='.json_encode($response->json('data.wps_payroll_batch.record_count')));
    }

    public function test_wps_014_employee_cannot_generate_or_download_salary_exports(): void
    {
        $p = $this->wpsPeriod();
        $id = $this->postJson('/api/payroll-periods/'.$p->id.'/wps-export')->assertCreated()->json('data.wps_payroll_batch.id');
        $this->signIn('employee', 'self');
        $this->postJson('/api/payroll-periods/'.$p->id.'/wps-export')->assertForbidden();
        $this->getJson('/api/wps-payroll-batches/'.$id.'/download')->assertForbidden();
        $this->assertDatabaseCount('wps_payroll_batches', 1);
    }

    public function test_pay_027_export_rows_and_amounts_reconcile_to_approved_slips(): void
    {
        $p = $this->wpsPeriod();
        $id = $this->postJson('/api/payroll-periods/'.$p->id.'/wps-export')->assertCreated()->assertJsonPath('data.wps_payroll_batch.total_amount', '9000.00')->json('data.wps_payroll_batch.id');
        $batch = WpsPayrollBatch::findOrFail($id);
        $this->assertSame(1, $batch->items()->count());
        $this->assertSame('9000.00', number_format($batch->items()->sum('net_pay'), 2, '.', ''));
        $content = $this->get('/api/wps-payroll-batches/'.$id.'/download')->assertOk()->getContent();
        $this->assertStringContainsString('9000.00', $content);
        $this->assertStringContainsString('QA-PERSON', $content);
    }

    #[DataProvider('workforceBoundaries')]
    public function test_emi_002_explicit_effective_rule_workforce_boundaries(int $workers, string $category, int $min, ?int $max, bool $applicable): void
    {
        $result = app(EmiratisationComplianceService::class)->calculate(['emiratisation_applicable' => true,
            'emiratisation_category' => $category, 'economic_sector_code' => 'QA-SECTOR'],
            ['total_active_workers' => $workers, 'total_skilled_workers' => $workers],
            ['min_employee_count' => $min, 'max_employee_count' => $max, 'sector_codes_json' => ['QA-SECTOR'], 'required_uae_citizens' => 2,
                'annual_growth_percent' => 10, 'effective_from' => '2026-01-01']);
        $this->assertSame($applicable, $result['compliance_status'] !== 'not_applicable');
    }

    public static function workforceBoundaries(): array
    {
        return ['19' => [19, 'selected_20_to_49', 20, 49, false], '20' => [20, 'selected_20_to_49', 20, 49, true],
            '49' => [49, 'selected_20_to_49', 20, 49, true], '50' => [50, 'large_50_plus', 50, null, true], '51' => [51, 'large_50_plus', 50, null, true]];
    }

    public function test_emi_003_selected_sector_inclusion_and_exclusion(): void
    {
        foreach (['QA-SELECTED' => 'non_compliant', 'QA-EXCLUDED' => 'not_applicable'] as $sector => $expected) {
            $result = app(EmiratisationComplianceService::class)->calculate(['emiratisation_applicable' => true,
                'emiratisation_category' => 'selected_20_to_49', 'economic_sector_code' => $sector], ['total_active_workers' => 25],
                ['min_employee_count' => 20, 'max_employee_count' => 49, 'sector_codes_json' => ['QA-SELECTED'], 'required_uae_citizens' => 2]);
            $this->assertSame($expected, $result['compliance_status']);
        }
    }

    public function test_emi_004_skilled_denominator_and_emi_005_qualifying_flags(): void
    {
        $this->employee->update(['is_skilled_worker' => true, 'is_uae_citizen' => true]);
        Employee::create(['company_id' => $this->company->id, 'employee_code' => 'QA-NONSKILL', 'first_name' => 'Synthetic',
            'last_name' => 'Non skilled', 'display_name' => 'Synthetic Non skilled', 'status' => 'active', 'is_skilled_worker' => false, 'is_uae_citizen' => true]);
        Employee::create(['company_id' => $this->company->id, 'employee_code' => 'QA-INACTIVE', 'first_name' => 'Synthetic',
            'last_name' => 'Inactive', 'display_name' => 'Synthetic Inactive', 'status' => 'terminated', 'is_skilled_worker' => true, 'is_uae_citizen' => true]);
        $this->getJson('/api/compliance/emiratisation')->assertOk()->assertJsonPath('data.snapshot.total_active_workers', 2)
            ->assertJsonPath('data.snapshot.total_skilled_workers', 1)->assertJsonPath('data.snapshot.total_active_uae_citizens', 2)
            ->assertJsonPath('data.snapshot.total_skilled_uae_citizens', 1);
    }

    public function test_emi_006_departure_recalculates_current_counts_without_altering_prior_snapshot(): void
    {
        $this->employee->update(['is_skilled_worker' => true, 'is_uae_citizen' => true]);
        $id = $this->postJson('/api/compliance/emiratisation/snapshot')->assertCreated()->json('data.snapshot.id');
        $this->employee->update(['status' => 'terminated']);
        $this->getJson('/api/compliance/emiratisation')->assertJsonPath('data.snapshot.total_active_workers', 0)
            ->assertJsonPath('data.latest_snapshot.id', $id)->assertJsonPath('data.latest_snapshot.total_active_workers', 1);
    }

    public function test_emi_014_met_configured_target_preserves_date_and_rule_evidence(): void
    {
        $this->company->update(['emiratisation_applicable' => true, 'emiratisation_category' => 'selected_20_to_49']);
        $this->employee->update(['is_skilled_worker' => true, 'is_uae_citizen' => true]);
        // Explicit configured rule to isolate snapshot correctness from the known default-rate defect.
        DB::table('emiratisation_rules')->where('category', 'selected_20_to_49')->update(['min_employee_count' => 1,
            'max_employee_count' => 49, 'required_uae_citizens' => 1, 'sector_codes_json' => '[]']);
        $this->postJson('/api/compliance/emiratisation/snapshot')->assertCreated()->assertJsonPath('data.snapshot.compliance_status', 'compliant')
            ->assertJsonPath('data.snapshot.missing_uae_citizens', 0)->assertJsonPath('data.snapshot.snapshot_date', '2026-11-14');
        $this->assertDatabaseHas('emiratisation_snapshots', ['total_active_workers' => 1, 'required_uae_citizens' => 1]);
    }

    public function test_eos_014_independent_manual_settlement_totals_reconcile(): void
    {
        // Short service deliberately removes gratuity from this independent addition/subtraction fixture.
        $this->employee->update(['hire_date' => '2026-01-01']);
        $id = $this->postJson('/api/employees/'.$this->employee->id.'/termination', ['termination_date' => '2026-04-15',
            'termination_type' => 'contract_end', 'leave_encashment_amount' => '1200.00', 'notice_paid_amount' => '500.00',
            'other_earnings_amount' => '250.00', 'deductions_amount' => '300.00'])->assertCreated()
            ->assertJsonPath('data.employee_termination.final_settlement_amount', '1650.00')->json('data.employee_termination.id');
        $this->assertDatabaseHas('employee_terminations', ['id' => $id, 'final_settlement_amount' => '1650.00']);
    }

    public function test_ess_004_self_balance_matches_ledger_and_excludes_other_employees(): void
    {
        $type = LeaveType::where('code', 'annual_leave')->firstOrFail();
        EmployeeLeaveBalance::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'leave_type_id' => $type->id,
            'leave_year' => 2026, 'opening_balance' => 2, 'accrued_days' => 30, 'used_days' => 5, 'pending_days' => 1, 'closing_balance' => 26]);
        $user = $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $user->id]);
        $this->getJson('/api/leave-balances?leave_year=2026')->assertOk()->assertJsonCount(1, 'data.leave_balances')
            ->assertJsonPath('data.leave_balances.0.employee_id', $this->employee->id)->assertJsonPath('data.leave_balances.0.closing_balance', '26.00');
    }

    public function test_ess_008_employee_submission_appears_in_authorized_manager_pending_list(): void
    {
        $user = $this->signIn('employee', 'self');
        $this->employee->update(['user_id' => $user->id]);
        $id = $this->postJson('/api/leave-requests', $this->leavePayload())->assertCreated()->json('data.leave_request.id');
        $this->signIn('hr_manager');
        $this->getJson('/api/leave-requests?status=pending')->assertOk()->assertJsonPath('data.leave_requests.0.id', $id)
            ->assertJsonPath('data.leave_requests.0.status', 'pending');
    }

    public function test_rep_001_employee_summary_and_rep_002_attendance_totals_match_detail(): void
    {
        AttendanceRecord::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'date' => '2026-11-14', 'status' => 'present', 'source' => 'manual']);
        AttendanceRecord::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'date' => '2026-11-13', 'status' => 'absent', 'source' => 'manual']);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.dashboard.employee_counts.active', 1)
            ->assertJsonPath('data.dashboard.employee_counts.total', 1)->assertJsonPath('data.dashboard.attendance_today.recorded', 1)
            ->assertJsonPath('data.dashboard.attendance_today.present', 1)->assertJsonPath('data.dashboard.attendance_today.absent', 0);
    }

    public function test_rep_003_leave_balance_list_reconciles_each_ledger_field(): void
    {
        $this->getJson('/api/compliance/settings')->assertOk();
        CompanyComplianceSetting::query()->where('company_id', $this->company->id)->update(['annual_leave_max_carry_forward_days' => 5]);
        $this->postJson('/api/leave-balances', ['employee_id' => $this->employee->id, 'leave_type_id' => LeaveType::where('code', 'annual_leave')->value('id'),
            'leave_year' => 2026, 'opening_balance' => 2, 'accrued_days' => 30, 'carried_forward_days' => 1, 'adjusted_days' => 3])->assertOk();
        $this->getJson('/api/leave-balances?leave_year=2026')->assertJsonPath('data.leave_balances.0.opening_balance', '2.00')
            ->assertJsonPath('data.leave_balances.0.accrued_days', '30.00')->assertJsonPath('data.leave_balances.0.closing_balance', '36.00');
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->id, 'closing_balance' => '36.00']);
    }

    public function test_rep_004_finalized_payroll_detail_reconciles_to_items(): void
    {
        $p = $this->period();
        $this->postJson('/api/payroll-periods/'.$p->id.'/run')->assertOk();
        $this->postJson('/api/payroll-periods/'.$p->id.'/approve')->assertOk();
        $slip = $p->payslips()->firstOrFail();
        $this->assertSame('approved', $slip->status);
        $this->assertSame('9000.00', $slip->net_pay);
        $this->assertEquals(9000, $slip->items()->where('type', 'earning')->sum('amount'));
        $this->getJson('/api/payroll-periods/'.$p->id)->assertJsonPath('data.payslips.0.net_pay', '9000.00');
    }

    public function test_rep_005_wps_summary_amount_status_reconciles_with_transfer_items(): void
    {
        $p = $this->wpsPeriod();
        $id = $this->postJson('/api/payroll-periods/'.$p->id.'/wps-export')->assertCreated()->json('data.wps_payroll_batch.id');
        $this->getJson('/api/wps-payroll-batches/'.$id)->assertOk()->assertJsonPath('data.wps_payroll_batch.total_amount', '9000.00')
            ->assertJsonPath('data.wps_payroll_batch.status', 'generated')->assertJsonPath('data.wps_payroll_batch.record_count', 1);
        $this->assertEquals(9000, WpsPayrollBatch::findOrFail($id)->items()->sum('net_pay'));
    }

    public function test_rep_007_attendance_date_filter_honors_inclusive_boundaries(): void
    {
        foreach (['2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12'] as $date) {
            AttendanceRecord::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
                'date' => $date, 'status' => 'present', 'source' => 'manual']);
        }
        $rows = $this->getJson('/api/attendance-records?date_from=2026-11-10&date_to=2026-11-11')->assertOk()->json('data.attendance_records');
        $dates = array_column($rows, 'date');
        sort($dates);
        $this->assertSame(['2026-11-10', '2026-11-11'], $dates);
    }

    public function test_wps_012_invalid_proof_is_rejected_without_storage_or_verification(): void
    {
        Storage::fake('local');
        $p = $this->wpsPeriod();
        $id = $this->postJson('/api/payroll-periods/'.$p->id.'/wps-export')->assertCreated()->json('data.wps_payroll_batch.id');
        $this->post('/api/wps-payroll-batches/'.$id.'/proofs', ['proof_type' => 'bank_confirmation',
            'file' => UploadedFile::fake()->create('unsafe.exe', 2, 'application/octet-stream')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('wps_transfer_proofs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame('missing', WpsPayrollBatch::findOrFail($id)->proof_status);
    }

    public function test_adm_011_platform_plan_creation_has_an_actor_target_action_timestamp_audit(): void
    {
        $this->signIn('super_admin', 'global');
        $id = $this->postJson('/api/platform/billing/plans', ['name' => 'QA audited plan', 'code' => 'QA-AUDIT',
            'billing_cycle' => 'monthly', 'price' => '10.00', 'currency' => 'AED', 'status' => 'active'])
            ->assertCreated()->json('data.subscription_plan.id');
        $log = AuditLog::where('auditable_type', SubscriptionPlan::class)->where('auditable_id', $id)->first();
        $this->assertNotNull($log, 'Platform subscription plan creation persisted without an audit event.');
        $this->assertSame($this->actor->id, $log->actor_user_id);
        $this->assertNotNull($log->created_at);
        $this->assertStringContainsString('created', $log->action);
    }

    public function test_org_011_currency_configuration_preserves_decimal_salary_and_currency(): void
    {
        $this->putJson('/api/company', ['name' => $this->company->name, 'country' => 'AE', 'default_currency' => 'USD',
            'timezone' => 'Asia/Dubai', 'status' => 'active', 'emiratisation_category' => 'not_applicable'])->assertOk();
        $this->getJson('/api/company')->assertJsonPath('data.company.default_currency', 'USD');
        $this->assertSame('USD', $this->company->fresh()->default_currency);
        $this->assertSame('9000.00', $this->employee->fresh()->basic_salary);
        $result = app(PayrollCalculator::class)->calculateEmployee($this->employee->fresh(), $this->period());
        $this->assertSame('9000.00', number_format($result['net_pay'], 2, '.', ''));
    }
}
