<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class PlatformBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_create_plan_assign_subscription_and_manage_invoice(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $company = Company::query()->create(['name' => 'Client Company']);
        $superAdmin = $this->userWithRole('super_admin');

        Sanctum::actingAs($superAdmin);

        $planId = $this->postJson('/api/platform/billing/plans', [
            'name' => 'Growth',
            'code' => 'growth',
            'billing_cycle' => 'monthly',
            'price' => 499,
            'currency' => 'AED',
            'max_employees' => 100,
            'features' => ['HRM', 'Payroll'],
            'status' => 'active',
        ])->assertCreated()
            ->assertJsonPath('data.subscription_plan.code', 'growth')
            ->json('data.subscription_plan.id');

        $subscriptionId = $this->postJson("/api/platform/billing/companies/{$company->id}/subscription", [
            'subscription_plan_id' => $planId,
            'status' => 'active',
            'starts_on' => '2026-06-01',
            'current_period_starts_on' => '2026-06-01',
            'current_period_ends_on' => '2026-06-30',
            'notes' => 'Initial paid subscription.',
        ])->assertCreated()
            ->assertJsonPath('data.company_subscription.status', 'active')
            ->assertJsonPath('data.company_subscription.plan.code', 'growth')
            ->json('data.company_subscription.id');

        $invoiceId = $this->postJson("/api/platform/billing/companies/{$company->id}/invoices", [
            'company_subscription_id' => $subscriptionId,
            'invoice_number' => 'INV-2026-0001',
            'issue_date' => '2026-06-01',
            'due_date' => '2026-06-15',
            'subtotal' => 499,
            'tax_amount' => 24.95,
            'total_amount' => 523.95,
            'currency' => 'AED',
            'status' => 'open',
        ])->assertCreated()
            ->assertJsonPath('data.billing_invoice.invoice_number', 'INV-2026-0001')
            ->json('data.billing_invoice.id');

        $this->postJson("/api/platform/billing/invoices/{$invoiceId}/mark-paid")
            ->assertOk()
            ->assertJsonPath('data.billing_invoice.status', 'paid');

        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'action' => 'company_subscription.assigned']);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'action' => 'billing_invoice.created']);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'action' => 'billing_invoice.paid']);
    }

    public function test_company_admin_cannot_manage_platform_billing(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $company = Company::query()->create(['name' => 'Client Company']);
        $companyAdmin = $this->userWithRole('company_admin', $company);

        Sanctum::actingAs($companyAdmin);

        $this->postJson('/api/platform/billing/plans', [
            'name' => 'Starter',
            'code' => 'starter',
            'billing_cycle' => 'monthly',
            'price' => 199,
            'currency' => 'AED',
            'status' => 'active',
        ])->assertForbidden();
    }

    public function test_company_admin_can_view_current_company_billing_summary(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $company = Company::query()->create(['name' => 'Client Company']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Starter',
            'code' => 'starter',
            'billing_cycle' => 'monthly',
            'price' => 199,
            'currency' => 'AED',
            'status' => 'active',
        ]);
        $subscription = CompanySubscription::query()->create([
            'company_id' => $company->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'trialing',
            'starts_on' => '2026-06-01',
            'trial_ends_on' => '2026-06-15',
        ]);
        BillingInvoice::query()->create([
            'company_id' => $company->id,
            'company_subscription_id' => $subscription->id,
            'invoice_number' => 'INV-2026-0002',
            'issue_date' => '2026-06-01',
            'due_date' => '2026-06-15',
            'subtotal' => 199,
            'tax_amount' => 9.95,
            'total_amount' => 208.95,
            'currency' => 'AED',
            'status' => 'open',
        ]);
        $companyAdmin = $this->userWithRole('company_admin', $company);

        Sanctum::actingAs($companyAdmin);

        $this->getJson('/api/billing/current')
            ->assertOk()
            ->assertJsonPath('data.company_subscription.status', 'trialing')
            ->assertJsonPath('data.company_subscription.plan.code', 'starter')
            ->assertJsonPath('data.billing_invoices.0.invoice_number', 'INV-2026-0002');
    }

    public function test_subscription_reassignment_closes_only_live_subscriptions_for_its_company(): void
    {
        [$company, $plan] = $this->platformBillingFixture();
        $otherCompany = Company::query()->create(['name' => 'Independent Company']);
        $active = $this->subscription($company, $plan, 'active');
        $trial = $this->subscription($company, $plan, 'trialing');
        $historical = $this->subscription($company, $plan, 'cancelled');
        $foreign = $this->subscription($otherCompany, $plan, 'active');

        $this->postJson("/api/platform/billing/companies/{$company->id}/subscription", [
            'subscription_plan_id' => $plan->id, 'status' => 'active', 'starts_on' => '2026-07-01',
        ])->assertCreated();

        $this->assertSame('cancelled', $active->fresh()->status);
        $this->assertSame('2026-07-01', $active->fresh()->cancelled_on?->toDateString());
        $this->assertSame('cancelled', $trial->fresh()->status);
        $this->assertNull($historical->fresh()->cancelled_on);
        $this->assertSame('active', $foreign->fresh()->status);
        $this->assertSame(2, AuditLog::query()->where('action', 'company_subscription.superseded')->count());
    }

    public function test_future_assignment_does_not_cancel_the_current_subscription(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-07-01T00:30:00+04:00'));
        [$company, $plan] = $this->platformBillingFixture();
        $company->update(['timezone' => 'Asia/Dubai']);
        $current = $this->subscription($company, $plan, 'active');

        $future = $this->postJson("/api/platform/billing/companies/{$company->id}/subscription", [
            'subscription_plan_id' => $plan->id, 'status' => 'active', 'starts_on' => '2026-07-02',
        ])->assertCreated()->json('data.company_subscription.id');

        $this->assertSame('active', $current->fresh()->status);
        $this->assertNull($current->fresh()->cancelled_on);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'company_subscription.superseded']);
        Sanctum::actingAs($this->userWithRole('company_admin', $company));
        $this->getJson('/api/billing/current')->assertOk()->assertJsonPath('data.company_subscription.id', $current->id);

        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-07-02T00:00:00+04:00'));
        $this->getJson('/api/billing/current')->assertOk()->assertJsonPath('data.company_subscription.id', $future);
    }

    public function test_inactive_history_keeps_the_effective_subscription_and_its_invoice_links(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-07-01T12:00:00+04:00'));
        [$company, $plan] = $this->platformBillingFixture();
        $current = $this->subscription($company, $plan, 'active');
        $invoice = $this->invoice($company);
        $invoice->update(['company_subscription_id' => $current->id]);

        foreach (['cancelled', 'past_due'] as $inactive) {
            $this->postJson("/api/platform/billing/companies/{$company->id}/subscription", [
                'subscription_plan_id' => $plan->id, 'status' => $inactive, 'starts_on' => '2026-06-15',
            ])->assertCreated();
        }

        $this->assertSame('active', $current->fresh()->status);
        $this->assertSame($current->id, $invoice->fresh()->company_subscription_id);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'company_subscription.superseded']);
        Sanctum::actingAs($this->userWithRole('company_admin', $company));
        $this->getJson('/api/billing/current')->assertOk()->assertJsonPath('data.company_subscription.id', $current->id);
    }

    public function test_paid_invoice_creation_persists_the_reference_for_idempotent_retry(): void
    {
        [$company] = $this->platformBillingFixture();
        $payload = [
            'invoice_number' => 'SYNTHETIC-PAID', 'issue_date' => '2026-06-01', 'due_date' => '2026-06-25',
            'subtotal' => '499.00', 'total_amount' => '499.00', 'currency' => 'AED',
            'status' => 'paid', 'payment_reference' => 'SYNTHETIC-PAYMENT-REF',
        ];
        $this->postJson("/api/platform/billing/companies/{$company->id}/invoices", [
            ...$payload, 'status' => 'open',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
        $invoice = $this->postJson("/api/platform/billing/companies/{$company->id}/invoices", $payload)
            ->assertCreated()->assertJsonPath('data.billing_invoice.payment_reference', 'SYNTHETIC-PAYMENT-REF')
            ->json('data.billing_invoice');
        $this->postJson("/api/platform/billing/invoices/{$invoice['id']}/mark-paid", [
            'payment_reference' => 'SYNTHETIC-PAYMENT-REF',
        ])->assertOk()->assertJsonPath('data.billing_invoice.paid_at', $invoice['paid_at']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'billing_invoice.paid']);
    }

    public function test_operator_can_record_a_yearly_replacement_without_rewriting_monthly_invoice_history(): void
    {
        [$company, $monthlyPlan] = $this->platformBillingFixture();
        $monthly = $this->subscription($company, $monthlyPlan, 'active');
        $monthly->update(['current_period_starts_on' => '2026-06-01', 'current_period_ends_on' => '2026-06-30']);
        $priorInvoice = $this->invoice($company);
        $priorInvoice->update(['company_subscription_id' => $monthly->id]);
        $yearlyPlan = SubscriptionPlan::query()->create([
            'name' => 'Growth yearly', 'code' => 'growth-yearly', 'billing_cycle' => 'yearly', 'price' => '4990.00',
            'status' => 'active',
        ]);

        $replacementId = $this->postJson("/api/platform/billing/companies/{$company->id}/subscription", [
            'subscription_plan_id' => $yearlyPlan->id, 'status' => 'active', 'starts_on' => '2026-07-01',
            'current_period_starts_on' => '2026-07-01', 'current_period_ends_on' => '2027-06-30',
        ])->assertCreated()
            ->assertJsonPath('data.company_subscription.plan.billing_cycle', 'yearly')
            ->assertJsonPath('data.company_subscription.current_period_ends_on', '2027-06-30')
            ->json('data.company_subscription.id');

        $this->postJson("/api/platform/billing/companies/{$company->id}/invoices", [
            'company_subscription_id' => $replacementId, 'invoice_number' => 'SYNTHETIC-YEARLY',
            'issue_date' => '2026-07-01', 'due_date' => '2026-07-15', 'subtotal' => '4990.00',
            'total_amount' => '4990.00', 'currency' => 'AED', 'status' => 'open',
        ])->assertCreated()->assertJsonPath('data.billing_invoice.total_amount', '4990.00');

        $this->assertSame('cancelled', $monthly->fresh()->status);
        $this->assertSame($monthly->id, $priorInvoice->fresh()->company_subscription_id);
        $this->assertSame('499.00', $priorInvoice->fresh()->total_amount);
    }

    public function test_repeated_invoice_payment_preserves_original_reference_timestamp_and_audit(): void
    {
        [$company] = $this->platformBillingFixture();
        $invoice = $this->invoice($company);
        $payment = "/api/platform/billing/invoices/{$invoice->id}/mark-paid";
        $this->travelTo(now()->setDate(2026, 6, 25)->setTime(10, 0));
        $response = $this->postJson($payment, ['payment_reference' => 'SYNTHETIC-TRANSFER-1'])->assertOk();
        $paidAt = $response->json('data.billing_invoice.paid_at');

        $this->travel(1)->day();
        $this->postJson($payment, ['payment_reference' => 'SYNTHETIC-TRANSFER-1'])->assertOk()
            ->assertJsonPath('data.billing_invoice.paid_at', $paidAt);
        $this->postJson($payment)->assertOk()->assertJsonPath('data.billing_invoice.paid_at', $paidAt);
        $this->postJson($payment, ['payment_reference' => 'DIFFERENT-TRANSFER'])->assertConflict();

        $this->assertSame('SYNTHETIC-TRANSFER-1', $invoice->fresh()->payment_reference);
        $this->assertSame(1, AuditLog::query()->where('action', 'billing_invoice.paid')->count());
        $this->assertSame('SYNTHETIC-TRANSFER-1', $response->json('data.billing_invoice.payment_reference'));
    }

    public function test_subscription_invoice_download_is_private_and_prints_recorded_currency_amount_and_period(): void
    {
        [$company, $plan] = $this->platformBillingFixture();
        $company->update(['name' => 'Example & Company']);
        $subscription = $this->subscription($company, $plan, 'active');
        $subscription->update(['current_period_starts_on' => '2026-06-01', 'current_period_ends_on' => '2026-06-30']);
        $invoice = $this->invoice($company);
        $invoice->update(['company_subscription_id' => $subscription->id, 'currency' => 'USD', 'total_amount' => '523.95']);
        $companyAdmin = $this->userWithRole('company_admin', $company);

        Sanctum::actingAs($companyAdmin);
        $this->get("/api/billing/invoices/{$invoice->id}/download")
            ->assertOk()
            ->assertDownload("invoice-{$invoice->id}.html")
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('Example & Company')
            ->assertSee($invoice->invoice_number)
            ->assertSee('2026-06-01 to 2026-06-30')
            ->assertSee('USD 523.95');

        $foreignCompany = Company::query()->create(['name' => 'Foreign Company']);
        Sanctum::actingAs($this->userWithRole('company_admin', $foreignCompany));
        $this->getJson("/api/billing/invoices/{$invoice->id}/download")->assertNotFound();
        $this->getJson("/api/billing/invoices/{$invoice->id}/download?scope_company_id={$company->id}")->assertForbidden();
    }

    public function test_void_invoice_cannot_be_marked_paid(): void
    {
        [$company] = $this->platformBillingFixture();
        $invoice = $this->invoice($company, 'void');

        $this->postJson("/api/platform/billing/invoices/{$invoice->id}/mark-paid")->assertConflict();

        $this->assertSame('void', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->paid_at);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'billing_invoice.paid']);
    }

    public function test_failed_audit_rolls_back_invoice_creation_and_payment(): void
    {
        [$company] = $this->platformBillingFixture();
        $invoice = $this->invoice($company);
        $this->mock(AuditLogger::class, function (Mockery\MockInterface $mock): void {
            $mock->shouldReceive('log')->twice()->andThrow(new \RuntimeException('Injected billing audit failure'));
        });

        $this->postJson("/api/platform/billing/companies/{$company->id}/invoices", [
            'invoice_number' => 'FAILED-AUDIT-INVOICE', 'issue_date' => '2026-06-01', 'due_date' => '2026-06-25',
            'subtotal' => '499.00', 'total_amount' => '499.00', 'currency' => 'AED', 'status' => 'open',
        ])->assertInternalServerError();
        $this->postJson("/api/platform/billing/invoices/{$invoice->id}/mark-paid")->assertInternalServerError();

        $this->assertDatabaseCount('billing_invoices', 1);
        $this->assertSame('open', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->paid_at);
    }

    public function test_assignment_audit_failure_rolls_back_replacement_and_previous_status(): void
    {
        [$company, $plan] = $this->platformBillingFixture();
        $previous = $this->subscription($company, $plan, 'active');
        $log = Mockery::mock(AuditLogger::class)->makePartial();
        $log->shouldReceive('log')->withArgs(fn ($request, string $action) => $action === 'company_subscription.assigned')
            ->once()->andThrow(new \RuntimeException('Injected subscription audit failure'));
        $this->instance(AuditLogger::class, $log);

        $this->postJson("/api/platform/billing/companies/{$company->id}/subscription", [
            'subscription_plan_id' => $plan->id, 'status' => 'active', 'starts_on' => '2026-07-01',
        ])->assertInternalServerError();

        $this->assertDatabaseCount('company_subscriptions', 1);
        $this->assertSame('active', $previous->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'company_subscription.superseded']);
    }

    private function platformBillingFixture(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);
        Sanctum::actingAs($this->userWithRole('super_admin'));
        $company = Company::query()->create(['name' => 'Client Company']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Growth', 'code' => 'growth', 'billing_cycle' => 'monthly', 'price' => 499, 'status' => 'active',
        ]);

        return [$company, $plan];
    }

    private function subscription(Company $company, SubscriptionPlan $plan, string $status): CompanySubscription
    {
        return CompanySubscription::query()->create([
            'company_id' => $company->id, 'subscription_plan_id' => $plan->id, 'status' => $status, 'starts_on' => '2026-06-01',
        ]);
    }

    private function invoice(Company $company, string $status = 'open'): BillingInvoice
    {
        return BillingInvoice::query()->create([
            'company_id' => $company->id, 'invoice_number' => 'SYNTHETIC-INVOICE-1', 'issue_date' => '2026-06-01',
            'due_date' => '2026-06-25', 'subtotal' => '499.00', 'total_amount' => '499.00', 'status' => $status,
        ]);
    }

    private function userWithRole(string $roleSlug, ?Company $company = null): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('slug', $roleSlug)->firstOrFail();

        $user->roles()->attach($role->id, [
            'company_id' => $company?->id,
            'scope' => $roleSlug === 'super_admin' ? 'global' : 'company',
        ]);

        return $user;
    }
}
