<?php

require_once __DIR__.'/runtime-profile.php';

try {
    if (PHP_VERSION_ID < 80500) {
        throw new RuntimeException('Install PHP 8.5 or later.');
    }
    foreach (['ctype', 'dom', 'fileinfo', 'mbstring', 'openssl', 'pdo_pgsql', 'session', 'xml'] as $extension) {
        if (! extension_loaded($extension)) {
            throw new RuntimeException('Install the PHP extension '.$extension.' for the selected PHP binary.');
        }
    }
    $profile = hrmQaDatabaseEnvironment();
    try {
        $connection = hrmQaConnect($profile);
    } catch (PDOException) {
        throw new RuntimeException('QA PostgreSQL is unavailable. Start the dedicated docker-compose.testing.yml postgres service and check the QA port and role.');
    }
    hrmQaAssertDisposableDatabase($connection, $profile);
    echo $connection->query('SHOW server_version')->fetchColumn().PHP_EOL;
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
