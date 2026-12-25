<?php

/** Dedicated PostgreSQL profile. Application database environment is never an input. */
function hrmQaDatabaseEnvironment(): array
{
    $defaults = json_decode(file_get_contents(__DIR__.'/runtime.json'), true, flags: JSON_THROW_ON_ERROR);
    $port = getenv('HRM_QA_PG_PORT') ?: $defaults['postgres_port'];
    if (! filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]])
        || in_array((int) $port, [5432, 5433], true)) {
        throw new RuntimeException('Use a dedicated loopback QA PostgreSQL port outside the application ports.');
    }

    return [
        'DB_CONNECTION' => 'pgsql', 'DB_HOST' => $defaults['postgres_host'], 'DB_PORT' => (string) $port,
        'DB_DATABASE' => $defaults['phpunit_database'], 'DB_USERNAME' => $defaults['postgres_user'],
        'DB_PASSWORD' => getenv('HRM_QA_PG_PASSWORD') ?: $defaults['postgres_password'],
        'DATABASE_URL' => '', 'DB_URL' => '',
    ];
}

function hrmQaTemporaryRoot(): string
{
    return rtrim(getenv('HRM_QA_TMPDIR') ?: sys_get_temp_dir(), DIRECTORY_SEPARATOR);
}

function hrmQaWorkerEnvironmentMatches(): bool
{
    $profile = hrmQaDatabaseEnvironment();
    unset($profile['DB_DATABASE']);
    foreach ($profile as $key => $expected) {
        if ((string) getenv($key) !== $expected) {
            return false;
        }
    }

    return true;
}

function hrmQaWorkerDirectory(string $directory, string $kind): bool
{
    return realpath(dirname($directory)) === realpath(hrmQaTemporaryRoot())
        && preg_match('/\Ahrm-'.preg_quote($kind, '/').'-race-[a-f0-9]{16}\z/', basename($directory));
}

/** Confirm that catalog operations are using the dedicated QA owner and database. */
function hrmQaAssertDisposableDatabase(PDO $connection, array $profile): void
{
    $probe = $connection->prepare(<<<'SQL'
        SELECT role.rolname,
               CASE WHEN role.rolcreatedb OR role.rolsuper THEN 'yes' ELSE 'no' END AS can_provision,
               CASE WHEN database.datdba = role.oid THEN 'yes' ELSE 'no' END AS owns_fixture_database
          FROM pg_roles AS role
          JOIN pg_database AS database ON database.datname = ?
         WHERE role.rolname = current_user
        SQL);
    $probe->execute([$profile['DB_DATABASE']]);
    $result = $probe->fetch(PDO::FETCH_ASSOC);
    if (! $result || $result['rolname'] !== $profile['DB_USERNAME'] || $result['can_provision'] !== 'yes' || $result['owns_fixture_database'] !== 'yes') {
        throw new RuntimeException('QA requires the dedicated PostgreSQL role to own the configured fixture database and have CREATEDB.');
    }
}

function hrmQaConnect(array $profile): PDO
{
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5', $profile['DB_HOST'], $profile['DB_PORT'], $profile['DB_DATABASE']);

    return new PDO($dsn, $profile['DB_USERNAME'], $profile['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
