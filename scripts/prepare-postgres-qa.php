<?php

use App\Models\Branch;
use App\Models\Document;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Permission;
use App\Models\PlatformClient;
use App\Models\PublicHoliday;
use App\Models\Role;
use App\Models\User;
use App\Services\Tenancy\TenantDatabaseManager;
use Database\Seeders\IsolatedDemoClientsSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

// Synthetic browser fixtures on the separate QA container only. No resets.
$profile = require __DIR__.'/../qa/runtime-config.php';
$database = getenv('DB_DATABASE') ?: '';
$state = getenv('QA_SELENIUM_STATE') ?: '';
if (PHP_SAPI !== 'cli' || ! hrmQaWorkerEnvironmentMatches() || ! is_dir($state)
    || ! preg_match('/\Ahrm_browser_test(?:_[a-f0-9]{16})?\z/', $database)) {
    throw new RuntimeException('QA database guard refused setup.');
}
$pdo = new PDO('pgsql:host='.$profile['DB_HOST'].';port='.$profile['DB_PORT'].';dbname=postgres', $profile['DB_USERNAME'], $profile['DB_PASSWORD']);
$exists = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
$exists->execute([$database]);
if (! $exists->fetchColumn()) {
    $pdo->exec('CREATE DATABASE "'.$database.'"');
}
require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$refresh = in_array('--refresh-accounts', $argv, true);
if (! $refresh && Schema::hasTable('platform_clients') && PlatformClient::exists()) {
    throw new RuntimeException('QA fixtures already exist; reuse the generated accounts or use a new explicitly reviewed environment.');
}
if (! $refresh) {
    Artisan::call('migrate', ['--force' => true]);
    Artisan::call('db:seed', ['--class' => IsolatedDemoClientsSeeder::class, '--force' => true]);
}
$accounts = json_decode(file_get_contents(__DIR__.'/../automation/accounts.example.json'), true);
$accounts['frontend'] = getenv('FRONTEND_URL');
$accounts['api'] = rtrim(getenv('APP_URL'), '/').'/api';
$client = PlatformClient::where('client_code', 'demo')->firstOrFail();
$foreign = PlatformClient::where('client_code', 'retail')->value('company_id');
app(TenantDatabaseManager::class)->run($client, function () use (&$accounts, $foreign, $client) {
    $employees = Employee::orderBy('id')->get();
    $branch = Branch::orderBy('id')->firstOrFail();
    foreach (['branch_manager' => ['qa.branch', 'branch', ['employees.view', 'attendance.view', 'leave.view']],
        'qa_read_only' => ['qa.custom', 'company', ['employees.view']],
        'employee' => ['qa.unlinked', 'self', []]] as $slug => [$login, $scope, $permissions]) {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug, 'company_id' => $client->company_id]);
        if ($permissions) {
            $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));
        }
        $user = User::firstOrCreate(['username' => $login], ['name' => 'Synthetic '.$login, 'email' => $login.'@example.local',
            'password' => $login, 'status' => 'active']);
        $user->roles()->syncWithoutDetaching([$role->id => ['company_id' => $client->company_id, 'scope' => $scope,
            'branch_id' => $scope === 'branch' ? $branch->id : null]]);
        $level = ['branch_manager' => 'branch_manager', 'qa_read_only' => 'custom_role', 'employee' => 'unlinked_employee'][$slug];
        $accounts['accounts'][$level]['login'] = $login;
        $accounts['accounts'][$level]['scope_label'] = $scope.': synthetic QA fixture';
    }
    $own = User::where('username', 'employee.demo')->firstOrFail()->employeeRecord;
    $passport = Document::where('employee_id', $own->id)->where('document_type', 'passport')->first();
    if (! $passport) {
        $template = Document::firstOrFail();
        $passport = $template->replicate();
        $passport->employee_id = $own->id;
        $passport->document_type = 'passport';
        $passport->save();
    }
    $start = today()->addDays(14);
    while ($start->isWeekend() || LeaveRequest::where('employee_id', $own->id)->where('start_date', '<=', $start)->where('end_date', '>=', $start)->exists()
        || PublicHoliday::whereDate('holiday_date', $start)->exists()) {
        $start->addDay();
    }
    $accounts['accounts']['employee']['leave_fixture'] = ['type_id' => LeaveType::where('code', 'annual_leave')->value('id'),
        'start_date' => $start->toDateString(), 'end_date' => $start->toDateString()];
    foreach ($accounts['accounts'] as $level => &$account) {
        if ($account['platform']) {
            $selected = '?scope_company_id='.$client->company_id.'&scope_branch_id='.$branch->id;
            $inside = $employees->where('branch_id', $branch->id);
            $outside = $employees->first(fn ($e) => $e->branch_id !== $branch->id);
            $account['scope_checks'] = [
                ['path' => '/platform/clients', 'status' => 200],
                ['path' => '/employees'.$selected, 'status' => 200, 'ids_path' => 'data.employees', 'expected_ids' => $inside->pluck('id')->values()->all()],
                ['path' => '/employees/'.$outside->id.$selected, 'status' => 404],
            ];

            continue;
        }
        if ($level === 'unlinked_employee') {
            foreach ($account['probes'] as &$probe) {
                if ($probe['path'] === '/self/profile') {
                    $probe['status'] = 404;
                }
            }
            unset($probe);
        }
        $account['foreign_company_id'] = $foreign;
        $account['company'] = 'Demo UAE Company';
        $account['scope_checks'] = [['path' => '/employees?scope_company_id='.$foreign, 'status' => 403]];
        if (in_array($level, ['company_admin', 'hr_manager', 'payroll_manager', 'custom_role', 'branch_manager', 'department_manager'], true)) {
            $user = User::where('username', $account['login'])->firstOrFail()->load('roles.permissions');
            $departmentId = $user->roles->firstWhere('slug', 'department_manager')?->pivot->department_id;
            $allowed = match ($level) {
                'branch_manager' => $employees->where('branch_id', $branch->id),
                'department_manager' => $employees->where('department_id', $departmentId),
                default => $employees,
            };
            $account['scope_checks'][] = ['path' => '/employees', 'status' => 200, 'ids_path' => 'data.employees', 'expected_ids' => $allowed->pluck('id')->values()->all()];
            $outside = $employees->first(fn ($e) => ! $allowed->contains('id', $e->id));
            if ($outside) {
                $account['scope_checks'][] = ['path' => '/employees/'.$outside->id, 'status' => 404];
            }
            if (in_array($level, ['branch_manager', 'custom_role'], true)) {
                $account['salary_fields_visible'] = false;
            }
        } else {
            $account['scope_checks'][] = ['path' => '/me', 'status' => 200];
            $account['scope_checks'][] = ['path' => '/self/profile', 'status' => $level === 'employee' ? 200 : 404];
        }
    }
});
file_put_contents($state.'/accounts.json', json_encode($accounts, JSON_PRETTY_PRINT));
echo "Isolated PostgreSQL browser fixtures ready.\n";
