<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\Tenancy\ProvisionClient;
use App\Services\Tenancy\TenantDatabaseManager;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;

/** Disposable PostgreSQL fixtures shared by the TEN-001 CLI and process tests. */
class PostgresTenancyFixture
{
    public const EMPLOYEE_ID = 7001;

    public static function writeEvidence(string $filename, array $evidence): void
    {
        $directory = getenv('HRM_QA_EVIDENCE_DIR') ?: base_path('../reports/qa/raw');
        File::ensureDirectoryExists($directory, 0700);
        File::put($directory.'/'.$filename, json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    public static function admin(): PDO
    {
        $profile = require __DIR__.'/../../../qa/runtime-config.php';
        $config = DB::connection('pgsql')->getConfig();
        if (! app()->environment(['local', 'testing']) || $config['driver'] !== 'pgsql'
            || $config['host'] !== $profile['DB_HOST']
            || (string) $config['port'] !== $profile['DB_PORT'] || $config['username'] !== $profile['DB_USERNAME']
            || ! empty($config['url'])) {
            throw new RuntimeException('TEN-001 requires the disposable loopback QA PostgreSQL profile.');
        }

        $admin = self::connect('postgres', $profile);
        hrmQaAssertDisposableDatabase($admin, $profile);

        return $admin;
    }

    public static function create(string $database): array
    {
        if (! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', $database)) {
            throw new RuntimeException('Invalid disposable central database identifier.');
        }
        $admin = self::admin();
        $admin->exec('CREATE DATABASE "'.$database.'"');
        $config = DB::connection('pgsql')->getConfig();
        unset($config['name'], $config['url'], $config['read'], $config['write']);
        $config['database'] = $database;
        config([
            'database.connections.ten001_central' => $config,
            'tenancy.central_connection' => 'ten001_central',
            'tenancy.template_connection' => 'ten001_central',
            'tenancy.provisioning_connection' => 'ten001_central',
            'tenancy.legacy_test_schema' => false,
        ]);
        DB::setDefaultConnection('ten001_central');
        Schema::clearResolvedInstance('db.schema');
        if (Artisan::call('migrate', ['--database' => 'ten001_central', '--force' => true]) !== 0) {
            throw new RuntimeException('Disposable platform migration failed.');
        }
        app(RoleAndPermissionSeeder::class)->run();
        $actor = User::create([
            'name' => 'TEN001 Fixture Operator', 'username' => 'ten001.operator',
            'email' => 'ten001.operator@example.test', 'password' => Str::random(40), 'status' => 'active',
        ]);
        $actor->roles()->attach(Role::where('slug', 'super_admin')->firstOrFail(), ['scope' => 'global']);
        $fixture = ['central_database' => $database, 'employee_id' => self::EMPLOYEE_ID, 'companies' => []];
        foreach (['A', 'B'] as $alias) {
            $password = Str::random(32);
            $login = 'ten001.'.strtolower($alias);
            $client = app(ProvisionClient::class)->register([
                'client_code' => 'ten001-'.strtolower($alias), 'company_name' => 'TEN001 Company '.$alias,
                'admin_name' => 'TEN001 Admin '.$alias, 'admin_username' => $login,
                'admin_email' => $login.'@example.test', 'admin_password' => $password,
            ], $actor);
            if ($client->provisioning_status !== 'ready') {
                throw new RuntimeException('Disposable client '.$alias.' did not become ready.');
            }
            $details = app(TenantDatabaseManager::class)->run($client, function () use ($client, $alias) {
                $branch = Branch::firstOrFail();
                $employee = Employee::forceCreate([
                    'id' => self::EMPLOYEE_ID, 'company_id' => $client->company_id, 'branch_id' => $branch->id,
                    'employee_code' => 'TEN001-'.$alias, 'first_name' => 'TEN001', 'last_name' => 'Employee '.$alias,
                    'display_name' => 'TEN001 Employee '.$alias, 'status' => 'draft', 'phone' => 'TEN001-PHONE-'.$alias.'-initial',
                ]);

                return ['branch_id' => $branch->id, 'employee_code' => $employee->employee_code, 'display_name' => $employee->display_name,
                    'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'phone' => $employee->phone];
            });
            $fixture['companies'][$alias] = [
                'alias' => $alias, 'client_id' => $client->id, 'uuid' => $client->uuid, 'company_id' => $client->company_id,
                'database' => $client->database_name, 'company' => 'TEN001 Company '.$alias,
                'login' => $login, 'password' => $password, 'role' => 'company_admin', 'platform' => false, ...$details,
            ];
        }

        return $fixture;
    }

    public static function connection(string $database): PDO
    {
        if (! preg_match('/\A(?:hrm_ten001_[a-f0-9]{16}|hrm_client_[a-f0-9]{32})\z/', $database)) {
            throw new RuntimeException('Invalid fixture database identifier.');
        }

        return self::connect($database, require __DIR__.'/../../../qa/runtime-config.php');
    }

    private static function connect(string $database, array $profile): PDO
    {
        $dsn = 'pgsql:host='.$profile['DB_HOST'].';port='.$profile['DB_PORT'].';dbname='.$database;

        return new PDO($dsn, $profile['DB_USERNAME'], $profile['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public static function workerEnvironment(string $database): array
    {
        return [...(require __DIR__.'/../../../qa/runtime-config.php'), 'DB_DATABASE' => $database, 'HRM_POSTGRES_TEST' => '1'];
    }

    public static function workerPath(string $kind): string
    {
        require_once __DIR__.'/../../../qa/runtime-profile.php';

        return hrmQaTemporaryRoot().'/hrm-'.$kind.'-race-'.bin2hex(random_bytes(8));
    }

    /** Independent PDO oracles never use TenantDatabaseManager to choose a database. */
    public static function inspect(array $fixture): array
    {
        self::admin();
        $result = ['tenants' => []];
        foreach ($fixture['companies'] as $alias => $company) {
            $pdo = self::connection($company['database']);
            $result['tenants'][$alias] = [
                'driver' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
                'database' => $pdo->query('SELECT current_database()')->fetchColumn(),
                'employee' => $pdo->query('SELECT id, company_id, employee_code, display_name, phone FROM employees WHERE id = '.self::EMPLOYEE_ID)->fetch(PDO::FETCH_ASSOC),
                'foreign_markers' => (int) $pdo->query("SELECT count(*) FROM employees WHERE phone LIKE 'TEN001-PHONE-".($alias === 'A' ? 'B' : 'A')."-%'")->fetchColumn(),
            ];
        }
        $central = self::connection($fixture['central_database']);
        $result['central'] = [
            'database' => $central->query('SELECT current_database()')->fetchColumn(),
            'employees_table' => $central->query("SELECT to_regclass('public.employees')")->fetchColumn(),
            'marker_matches' => [],
        ];
        foreach ($central->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $statement = $central->prepare('SELECT count(*) FROM "'.str_replace('"', '""', $table).'" t WHERE row_to_json(t)::text LIKE ?');
            $statement->execute(['%TEN001-PHONE-%']);
            if ($count = (int) $statement->fetchColumn()) {
                $result['central']['marker_matches'][$table] = $count;
            }
        }

        return $result;
    }

    public static function cleanup(string $database): void
    {
        $admin = self::admin();
        if (! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', $database)) {
            throw new RuntimeException('Cleanup refused a non-TEN-001 database.');
        }
        $exists = $admin->prepare("SELECT CASE WHEN pg_get_userbyid(datdba) = current_user THEN 'yes' ELSE 'no' END AS owned FROM pg_database WHERE datname = ?");
        $exists->execute([$database]);
        $owner = $exists->fetch(PDO::FETCH_ASSOC);
        if (! $owner) {
            return;
        }
        if ($owner['owned'] !== 'yes') {
            throw new RuntimeException('Cleanup refused a central database with an unexpected owner.');
        }
        $central = self::connection($database);
        $clients = $central->query("SELECT to_regclass('public.platform_clients')")->fetchColumn()
            ? $central->query('SELECT database_name FROM platform_clients')->fetchAll(PDO::FETCH_COLUMN) : [];
        // Only databases registered in this uniquely allocated disposable central DB are eligible.
        foreach ([...$clients, $database] as $name) {
            if ($name !== $database && ! preg_match('/\Ahrm_client_[a-f0-9]{32}\z/', $name)) {
                throw new RuntimeException('Cleanup refused an unmanaged client database.');
            }
            $exists->execute([$name]);
            $owner = $exists->fetch(PDO::FETCH_ASSOC);
            if ($owner && $owner['owned'] !== 'yes') {
                throw new RuntimeException('Cleanup refused a client database with an unexpected owner.');
            }
        }
        foreach ([...$clients, $database] as $name) {
            $admin->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
        }
    }
}
