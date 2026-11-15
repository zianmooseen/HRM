<?php

// Export only registered, pure PHPUnit data providers; never boot Laravel or connect to an application database.
require __DIR__.'/../backend/vendor/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;

$output = [];
foreach (json_decode(file_get_contents(__DIR__.'/backend-dataset-tests.json'), true, flags: JSON_THROW_ON_ERROR) as $key) {
    [$class, $method] = explode('::', $key);
    $reflection = new ReflectionMethod($class, $method);
    $attributes = $reflection->getAttributes(DataProvider::class);
    if (count($attributes) !== 1) {
        throw new RuntimeException('Expected exactly one registered data provider: '.$key);
    }
    $provider = $attributes[0]->getArguments()[0];
    foreach ($class::$provider() as $name => $values) {
        if (! preg_match('/^([A-Z]+-\d{3}) /', $name, $match)) {
            throw new RuntimeException('Missing story prefix on dataset: '.$key.' '.$name);
        }
        $output[$key][$name] = $match[1];
    }
}
echo json_encode($output, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
