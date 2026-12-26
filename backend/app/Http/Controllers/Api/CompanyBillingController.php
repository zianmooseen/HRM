<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Resources\BillingInvoiceResource;
use App\Http\Resources\CompanySubscriptionResource;
use App\Models\Company;
use App\Services\Auth\CompanyAccess;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\HeaderUtils;

class CompanyBillingController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(private readonly CompanyAccess $access) {}

    public function current(Request $request): JsonResponse
    {
        $company = $this->centralCompany($request);
        $today = CarbonImmutable::today($company->timezone ?: config('app.timezone'))->toDateString();
        $effective = $company->subscriptions()->with('plan')->whereDate('starts_on', '<=', $today)
            ->orderByDesc('starts_on')->latest('id');
        $subscription = (clone $effective)->whereIn('status', ['active', 'trialing'])
            ->where(fn ($query) => $query->whereNull('cancelled_on')->orWhereDate('cancelled_on', '>', $today))
            ->first() ?? $effective->first();
        $invoices = $company->billingInvoices()->latest('issue_date')->latest('id')->limit(5)->get();

        return $this->success('Company billing retrieved.', [
            'company_subscription' => $subscription ? new CompanySubscriptionResource($subscription) : null,
            'billing_invoices' => BillingInvoiceResource::collection($invoices),
        ]);
    }

    public function downloadInvoice(Request $request, int $invoice): Response
    {
        $company = $this->centralCompany($request);
        $record = $company->billingInvoices()
            ->with(['subscription' => fn ($query) => $query->where('company_id', $company->id)])
            ->findOrFail($invoice);
        $subscription = $record->subscription;
        $periodStart = $subscription?->current_period_starts_on?->toDateString();
        $periodEnd = $subscription?->current_period_ends_on?->toDateString();

        return response()->view('billing.invoice', compact('company', 'record', 'periodStart', 'periodEnd'), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', "invoice-{$record->id}.html"),
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function centralCompany(Request $request): Company
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $this->access->ensurePermission($user, 'companies.view');
        $company = $this->access->ensureCompany($user);

        // Billing is platform-owned and is not rolled back with client HR records.
        if (app(TenantDatabaseManager::class)->current()) {
            $company = Company::on(config('tenancy.central_connection'))->findOrFail($company->id);
        }

        return $company;
    }
}
