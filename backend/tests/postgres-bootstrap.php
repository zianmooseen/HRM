<?php

require __DIR__.'/../vendor/autoload.php';
$environment = require __DIR__.'/../../qa/runtime-config.php';
hrmQaAssertDisposableDatabase(hrmQaConnect($environment), $environment);
foreach ($environment as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
