<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var callable(?GouveaTech\Core\Environment\Environment): App\Bootstrap\ApiApplication $factory */
$factory = require dirname(__DIR__) . '/bootstrap/app.php';
$app = $factory(null);

try {
    $app->handleGlobals();
} finally {
    $app->shutdown();
}
