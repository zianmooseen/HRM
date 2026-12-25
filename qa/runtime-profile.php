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
