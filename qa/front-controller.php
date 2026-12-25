<?php

require_once __DIR__.'/runtime-profile.php';
if (PHP_SAPI !== 'fpm-fcgi' || getenv('QA_BROWSER_RUN') !== '1' || getenv('APP_ENV') !== 'local'
    || ! hrmQaWorkerEnvironmentMatches()
    || ! preg_match('/\Ahrm_ten001_[a-f0-9]{16}\z/', getenv('DB_DATABASE') ?: '')) {
    http_response_code(503);
    exit('Isolated QA runtime required.');
}
date_default_timezone_set('Asia/Dubai');
define('HRM_QA_BROWSER_FIXTURE', true);
// Keep the security/cache clock live. Domain calculation tests use explicit
// frozen dates; freezing Carbon here would distort session and throttle expiry.
// Reuse the guarded regression controller: normal Laravel kernel and optional
// employee-query barrier, never mock application data or bypass middleware.
require __DIR__.'/../automation/tenancy_front_controller.php';
