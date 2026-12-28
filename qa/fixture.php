<?php

use App\Models\BillingInvoice;
use App\Models\Branch;
use App\Models\CompanySubscription;
use App\Models\Document;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Permission;
use App\Models\PlatformClient;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonImmutable;
use Database\Seeders\DashboardScenarioSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PostgresTenancyFixture;

// Opt-in CLI fixture adapter; only the existing disposable PostgreSQL server.
require_once __DIR__.'/runtime-profile.php';
if (PHP_SAPI !== 'cli' || ! hrmQaWorkerEnvironmentMatches() || getenv('QA_BROWSER_RUN') !== '1'
    || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    throw new RuntimeException('QA environment guard refused fixture access.');
}
require __DIR__.'/../backend/vendor/autoload.php';
require __DIR__.'/../backend/tests/Support/PostgresTenancyFixture.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Carbon::setTestNow('2026-12-06 12:00:00 Asia/Dubai');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 Asia/Dubai');
$path = getenv('TEN001_STATE').'/qa-fixture.json';
if (in_array($argv[1] ?? '', ['session-fingerprint', 'expire-session'], true)) {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $plain = $app['encrypter']->decrypt(urldecode($input['cookie']), false);
    $sessionId = substr($plain, 41);
    if (! preg_match('/\A[a-zA-Z0-9]{40}\z/', $sessionId)) {
        throw new RuntimeException('Invalid fixture session cookie.');
    }
    if ($argv[1] === 'expire-session') {
        $file = getenv('TEN001_STATE').'/storage/framework/sessions/'.$sessionId;
        if (! is_file($file)) {
            throw new RuntimeException('Fixture session file unavailable.');
        }
        if (! touch($file, time() - ((int) config('session.lifetime') * 60) - 60)) {
            throw new RuntimeException('Could not expire the isolated session file.');
        }
        echo 'Expired the owned synthetic session.';
    } else {
        echo hash('sha256', $sessionId);
    }
    exit;
}
if (($argv[1] ?? '') === 'cleanup') {
    PostgresTenancyFixture::cleanup(getenv('DB_DATABASE'));
    exit;
}
if (($argv[1] ?? '') === 'inspect') {
    echo json_encode(PostgresTenancyFixture::inspect(json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === 'cleanup-records') {
    $f = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $entries = json_decode($argv[2] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    foreach ($entries as $entry) {
        if (! in_array($entry['alias'] ?? null, ['A', 'B'], true) || ! is_int($entry['id'] ?? null) || $entry['id'] <= 0
            || ! is_string($entry['code'] ?? null) || $entry['code'] === ''
            || in_array($entry['id'], $f['companies'][$entry['alias']]['employee_ids'], true)) {
            throw new RuntimeException('Cleanup refused a seed or unknown record.');
        }
        $company = $f['companies'][$entry['alias']];
        $client = PlatformClient::findOrFail($company['client_id']);
        app(TenantDatabaseManager::class)->run($client, function () use ($entry, $company): void {
            $query = Employee::query()->whereKey($entry['id'])->where('company_id', $company['company_id']);
            $employee = $query->first();
            if (! $employee) {
                return;
            }
            if ($employee->employee_code !== $entry['code']) {
                throw new RuntimeException('Cleanup refused a record with a different employee code.');
            }
            if ($employee->delete() !== true || $query->exists()) {
                throw new RuntimeException('Tracked employee was not removed from the active fixture.');
            }
        });
    }
    exit;
}
if (($argv[1] ?? '') !== 'setup') {
    throw new RuntimeException('Expected setup or cleanup.');
}
$fixture = PostgresTenancyFixture::create(getenv('DB_DATABASE'));
$fixture['version'] = 'qa-2026-12-06-v3';
$fixture['business_now'] = '2026-12-06T12:00:00+04:00';
$fixture['accounts'] = [];
$password = Str::random(40);
$operator = User::where('username', 'ten001.operator')->firstOrFail();
$operator->update(['password' => $password]);
$fixture['accounts']['platform'] = ['login' => $operator->username, 'password' => $password, 'role' => 'super_admin', 'client_id' => null];
foreach ($fixture['companies'] as $alias => &$info) {
    $client = PlatformClient::findOrFail($info['client_id']);
    app(TenantDatabaseManager::class)->run($client, function () use (&$fixture, &$info, $alias, $password) {
        $disabled = User::create(['name' => 'QA disabled', 'username' => 'qa.disabled.'.strtolower($alias), 'email' => 'disabled.'.strtolower($alias).'@example.test', 'password' => $password, 'status' => 'inactive']);
        $fixture['disabled_accounts'][$alias] = ['login' => $disabled->username, 'password' => $password];
        $admin = User::where('username', $info['login'])->firstOrFail();
        $copy = $admin->replicate();
        $copy->username = 'com.admin';
        $copy->email = 'com.admin@example.test';
        $copy->password = $password;
        $copy->save();
        $copy->roles()->attach(Role::where('slug', 'company_admin')->firstOrFail(), ['company_id' => $info['company_id'], 'scope' => 'company']);
        app(DemoDataSeeder::class)->run();
        app(DashboardScenarioSeeder::class)->run();
        foreach (User::all() as $user) {
            $user->update(['password' => $password]);
            $role = $user->roles()->first()?->slug;
            if ($user->username === $info['login'] || in_array($role, ['hr_manager', 'payroll_manager', 'department_manager', 'employee'], true)) {
                $key = $alias.'.'.($user->username === $info['login'] ? 'admin' : $role);
                $fixture['accounts'][$key] = ['login' => $user->username, 'password' => $password, 'role' => $role, 'company' => $info['company'], 'company_id' => $info['company_id'], 'client_id' => $info['client_id'], 'employee_id' => $user->employeeRecord?->id];
            }
        }
        $branch = Branch::firstOrFail();
        foreach (['branch_manager' => 'branch', 'qa_read_only' => 'company'] as $slug => $scope) {
            $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug, 'company_id' => $info['company_id']]);
            $role->permissions()->sync(Permission::whereIn('slug', ['employees.view'])->pluck('id'));
            $u = User::create(['name' => 'QA '.$slug, 'username' => 'qa.'.$slug, 'email' => 'qa.'.$slug.'@example.test', 'password' => $password, 'status' => 'active']);
            $u->roles()->attach($role, ['company_id' => $info['company_id'], 'scope' => $scope, 'branch_id' => $scope === 'branch' ? $branch->id : null]);
            $fixture['accounts'][$alias.'.'.$slug] = ['login' => $u->username, 'password' => $password, 'role' => $slug, 'company' => $info['company'], 'company_id' => $info['company_id'], 'client_id' => $info['client_id']];
        }
        $id = $alias === 'A' ? 8101 : 8201;
        Employee::forceCreate(['id' => $id, 'company_id' => $info['company_id'], 'branch_id' => $branch->id, 'employee_code' => 'QA-'.$alias.'-AR', 'first_name' => 'أحمد', 'last_name' => 'اختبار '.$alias, 'display_name' => 'أحمد اختبار '.$alias, 'status' => 'active', 'hire_date' => '2024-01-01', 'basic_salary' => '9000.00', 'phone' => 'QA-'.$alias]);
        $info['foreign_probe_id'] = $id;
        $info['employee_ids'] = Employee::orderBy('id')->pluck('id')->all();
        $info['branch_ids'] = Branch::orderBy('id')->pluck('id')->all();
        $foreignBranch = Branch::forceCreate(['id' => $alias === 'A' ? 9101 : 9102, 'company_id' => $info['company_id'], 'name' => 'QA exclusive '.$alias, 'code' => 'QA-'.$alias, 'status' => 'active']);
        $info['foreign_branch_id'] = $foreignBranch->id;
        if ($alias === 'B') {
            // Like the foreign employee and branch probes, keep this outside
            // the normal ID range of records created during either suite.
            $foreignPayroll = PayrollPeriod::forceCreate([
                'id' => 9202, 'company_id' => $info['company_id'],
                'period_start' => '2094-01-01', 'period_end' => '2094-01-31',
                'pay_date' => '2094-02-01', 'status' => 'draft', 'created_by' => $admin->id,
            ]);
            $info['foreign_payroll_period_id'] = $foreignPayroll->id;
        }
        $info['leave_types'] = LeaveType::pluck('id', 'code')->all();
        $info['documents'] = Document::get(['id', 'employee_id'])->toArray();
        foreach ($fixture['accounts'] as $key => &$account) {
            if (! str_starts_with($key, $alias.'.')) {
                continue;
            }
            $user = User::where('username', $account['login'])->firstOrFail();
            $pivot = $user->roles()->first()?->pivot;
            $query = Employee::query();
            if ($account['role'] === 'department_manager') {
                $query->where('department_id', $pivot->department_id);
            }
            if ($account['role'] === 'branch_manager') {
                $query->where('branch_id', $pivot->branch_id);
            }
            if ($account['role'] === 'employee') {
                $query->where('user_id', $user->id);
            }
            $account['expected_employee_ids'] = $query->orderBy('id')->pluck('id')->all();
        }
        unset($account);
        // Real harmless PDF bytes in the private per-run storage directory.
        foreach (Document::all() as $doc) {
            $contents = "%PDF-1.4\n% SYNTHETIC QA DOCUMENT\n%%EOF\n";
            $key = 'companies/'.$info['company_id'].'/qa/'.$doc->id.'.pdf';
            Storage::disk('local')->put($key, $contents);
            $doc->update(['disk' => 'local', 'path' => $key, 'size_bytes' => strlen($contents)]);
        }
    });
}
unset($info);
$plan = SubscriptionPlan::create(['code' => 'qa-monthly', 'name' => 'QA synthetic plan', 'billing_cycle' => 'monthly', 'price' => '799.00', 'currency' => 'AED', 'max_employees' => 500, 'status' => 'active']);
foreach ($fixture['companies'] as $alias => $info) {
    $subscription = CompanySubscription::create(['company_id' => $info['company_id'], 'subscription_plan_id' => $plan->id, 'status' => $alias === 'A' ? 'active' : 'trialing', 'starts_on' => '2026-12-01', 'trial_ends_on' => '2026-12-20', 'current_period_starts_on' => '2026-12-01', 'current_period_ends_on' => '2026-12-31', 'created_by' => $operator->id]);
    BillingInvoice::create(['company_id' => $info['company_id'], 'company_subscription_id' => $subscription->id, 'invoice_number' => 'QA-'.$alias.'-001', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-15', 'subtotal' => '799.00', 'tax_amount' => '39.95', 'total_amount' => '838.95', 'currency' => 'AED', 'status' => 'open', 'created_by' => $operator->id]);
}
$fixture['routes'] = [];
foreach ($app['router']->getRoutes() as $route) {
    if (str_starts_with($route->uri(), 'api/') || str_starts_with($route->uri(), 'sanctum/')) {
        $fixture['routes'][] = ['methods' => $route->methods(), 'uri' => $route->uri(), 'action' => $route->getActionName(), 'middleware' => $route->gatherMiddleware()];
    }
}
file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
chmod($path, 0600);
echo "Isolated QA fixtures prepared.\n";
