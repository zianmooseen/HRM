<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\PostgresTenancyFixture;

// CLI-only fixture adapter. It never loads credentials from a production environment.
require_once __DIR__.'/../qa/runtime-profile.php';
if (PHP_SAPI !== 'cli' || ! hrmQaWorkerEnvironmentMatches()
    || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    throw new RuntimeException('TEN-001 fixture adapter requires its isolated local database configuration.');
}
require __DIR__.'/../backend/vendor/autoload.php';
require __DIR__.'/../backend/tests/Support/PostgresTenancyFixture.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$path = getenv('TEN001_STATE').'/fixture.json';
switch ($argv[1] ?? '') {
    case 'setup':
        $fixture = PostgresTenancyFixture::create(getenv('DB_DATABASE'));
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        echo "Disposable TEN-001 fixtures ready.\n";
        break;
    case 'inspect':
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        echo json_encode(PostgresTenancyFixture::inspect($fixture), JSON_THROW_ON_ERROR)."\n";
        break;
    case 'cleanup':
        PostgresTenancyFixture::cleanup(getenv('DB_DATABASE'));
        echo "Disposable TEN-001 databases removed.\n";
        break;
    default:
        throw new RuntimeException('Expected setup, inspect or cleanup.');
}
