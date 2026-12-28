<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Mail\EmployeeInvitationMail;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\PlatformClient;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use App\Services\Auth\OrganizationContext;
use App\Services\Employees\LinkEmployeeAccount;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class EmployeeInvitationController extends Controller
{
    use RespondsWithApiEnvelope;

    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly CompanyAccess $access,
        private readonly AuditLogger $audit,
        private readonly LinkEmployeeAccount $accounts,
    ) {}

    public function store(Request $request, Employee $employee): JsonResponse
    {
        $origin = config('cors.configured_frontend_origin');
        abort_unless(config('mail.employee_invitations') && $origin, 503, 'Employee email invitations are unavailable.');
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $company = $this->access->ensureCompany($user);
        $client = $this->tenancy->current();
        abort_unless($client && (int) $client->company_id === $company->id, 404);
        abort_unless($user->hasRole('company_admin') || $user->hasRole('super_admin'), 403);
        $token = Str::random(64);

        $invitation = $employee->getConnection()->transaction(function () use ($request, $employee, $company, $user, $token) {
            $locked = Employee::whereKey($employee->id)->where('company_id', $company->id)
                ->when(OrganizationContext::current()?->branchId, fn ($query, $branch) => $query->where('branch_id', $branch))
                ->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canAccessEmployee($user, $locked, 'employees.update'), 403);
            abort_unless($this->eligible($locked), 409, 'This employee cannot use an invitation.');
            $email = $this->employeeEmail($locked);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['email' => ['Add a valid work or personal email to the employee profile.']]);
            }
            EmployeeInvitation::where('employee_id', $locked->id)->where('status', 'pending')->update(['status' => 'revoked']);
            $invitation = EmployeeInvitation::create([
                'company_id' => $company->id,
                'employee_id' => $locked->id,
                'invited_email' => $email,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDay(),
                'status' => 'pending',
                'invited_by' => $user->id,
            ]);
            $this->audit->log($request, 'employee.invitation_created', $locked, null, [
                'invitation_id' => $invitation->id, 'employee_id' => $locked->id,
            ]);

            return $invitation;
        });

        $link = $origin.'/accept-invitation#'.http_build_query(['client' => $client->client_code, 'token' => $token]);
        try {
            Mail::to($invitation->invited_email)->send(new EmployeeInvitationMail($link));
        } catch (TransportExceptionInterface $error) {
            EmployeeInvitation::whereKey($invitation->id)->where('status', 'pending')->update(['status' => 'revoked']);
            Log::warning('Employee invitation mail failed.', ['invitation_id' => $invitation->id, 'error_type' => $error::class]);
            abort(503, 'Unable to send the invitation. Please try again.');
        }

        return $this->success('Employee invitation sent.', ['expires_at' => $invitation->expires_at->toIso8601String()], 201);
    }

    public function accept(Request $request): JsonResponse
    {
        abort_unless(config('mail.employee_invitations'), 404);
        $data = $request->validate([
            'client_code' => ['required', 'string', 'max:50', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'token' => ['required', 'string', 'size:64', 'alpha_num:ascii'],
            'username' => ['required', 'string', 'max:255', 'regex:/\A[A-Za-z0-9._-]+\z/'],
            'password' => ['bail', 'required', 'string', 'min:12', 'confirmed', function ($attribute, $value, $fail) {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Use a password of at most 72 bytes with no null characters.');
                }
            }],
        ]);
        $client = PlatformClient::on(config('tenancy.central_connection'))
            ->where('client_code', $data['client_code'])->where('provisioning_status', 'ready')
            ->whereNull('maintenance_at')->first();
        abort_unless($client, 422, 'This invitation is invalid or has expired.');
        $hash = hash('sha256', $data['token']);

        try {
            $this->tenancy->run($client, function () use ($request, $client, $data, $hash): void {
                (new Employee)->getConnection()->transaction(function () use ($request, $client, $data, $hash): void {
                    $candidate = EmployeeInvitation::where('company_id', $client->company_id)->where('token_hash', $hash)->first();
                    abort_unless($candidate, 422, 'This invitation is invalid or has expired.');
                    $employee = Employee::whereKey($candidate->employee_id)->where('company_id', $client->company_id)
                        ->lockForUpdate()->first();
                    $invitation = EmployeeInvitation::whereKey($candidate->id)->where('status', 'pending')
                        ->where('expires_at', '>', now())->lockForUpdate()->first();
                    abort_unless($employee && $invitation && $this->eligible($employee)
                        && $invitation->invited_email === $this->employeeEmail($employee), 422, 'This invitation is invalid or has expired.');

                    validator(['username' => $data['username'], 'email' => $invitation->invited_email], [
                        'username' => 'unique:users,username', 'email' => 'unique:users,email',
                    ])->validate();

                    $account = $this->accounts->create($employee, [
                        'username' => $data['username'], 'email' => $invitation->invited_email, 'password' => $data['password'],
                    ], $invitation->invited_by);
                    $invitation->update(['status' => 'accepted', 'accepted_at' => now()]);
                    $auditRequest = clone $request;
                    $auditRequest->setUserResolver(fn () => $account);
                    $this->audit->log($auditRequest, 'employee.invitation_accepted', $employee, null, [
                        'invitation_id' => $invitation->id, 'employee_id' => $employee->id, 'user_id' => $account->id,
                    ]);
                });
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => ['That login is already in use.']]);
        }

        return $this->success('Employee login created. You can now sign in.', []);
    }

    private function employeeEmail(Employee $employee): string
    {
        return strtolower(trim((string) ($employee->work_email ?: $employee->personal_email)));
    }

    private function eligible(Employee $employee): bool
    {
        return ! $employee->user_id && in_array($employee->status, ['draft', 'onboarding', 'active', 'on_leave'], true);
    }
}
