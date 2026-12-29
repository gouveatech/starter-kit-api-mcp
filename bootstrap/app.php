<?php

declare(strict_types=1);

use App\Bootstrap\ApiApplication;
use App\Bootstrap\EnvironmentLoader;
use GouveaTech\Core\Environment\Environment;

return static function (?Environment $environment = null): ApiApplication {
    $root = dirname(__DIR__);

    return ApiApplication::create($root, $environment ?? EnvironmentLoader::forProject($root));
};
