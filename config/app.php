<?php

declare(strict_types=1);

use GouveaTech\Core\Environment\Environment;

return static function (Environment $env): array {
    return [
        'name' => $env->get('APP_NAME', 'GouveaTech API/MCP Starter Kit') ?? 'GouveaTech API/MCP Starter Kit',
        'env' => $env->applicationName('APP_ENV', 'production'),
        'debug' => $env->boolean('APP_DEBUG', false) ?? false,
    ];
};
