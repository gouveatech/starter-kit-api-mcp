<?php

declare(strict_types=1);

use GouveaTech\Core\Environment\Environment;

return static function (Environment $env): array {
    $root = dirname(__DIR__);
    $appEnv = strtolower(trim($env->get('APP_ENV', 'production') ?? 'production'));
    $max = $env->integer('API_RATE_LIMIT_MAX', 60) ?? 60;
    $window = $env->integer('API_RATE_LIMIT_WINDOW', 60) ?? 60;
    $rateLimitDriver = strtolower(trim($env->get('API_RATE_LIMIT_DRIVER', 'sqlite') ?? 'sqlite'));
    $tokensDriver = strtolower(trim($env->get('API_TOKENS_DRIVER', 'sqlite') ?? 'sqlite'));

    $defaultAllowEnvTokens = in_array($appEnv, ['local', 'testing'], true);
    $allowEnvTokens = $env->boolean('API_ALLOW_ENV_TOKENS', $defaultAllowEnvTokens) ?? $defaultAllowEnvTokens;

    return [
        'rate_limit' => [
            'driver' => $rateLimitDriver,
            'max' => max(1, $max),
            'window' => max(1, $window),
            'table_prefix' => trim($env->get('API_RATE_LIMIT_TABLE_PREFIX', 'gtr_') ?? 'gtr_'),
            'sqlite_path' => trim($env->get('API_RATE_LIMIT_SQLITE_PATH', $root . '/storage/rate-limit.sqlite') ?? ''),
            'file_dir' => trim($env->get('API_RATE_LIMIT_FILE_DIR', $root . '/storage/rate-limit') ?? ''),
            'mysql' => [
                'host' => trim($env->get('API_RATE_LIMIT_MYSQL_HOST', '') ?? ''),
                'port' => $env->integer('API_RATE_LIMIT_MYSQL_PORT', 3306) ?? 3306,
                'database' => trim($env->get('API_RATE_LIMIT_MYSQL_DATABASE', '') ?? ''),
                'username' => $env->get('API_RATE_LIMIT_MYSQL_USERNAME', '') ?? '',
                'password' => $env->get('API_RATE_LIMIT_MYSQL_PASSWORD', '') ?? '',
                'charset' => trim($env->get('API_RATE_LIMIT_MYSQL_CHARSET', 'utf8mb4') ?? 'utf8mb4'),
            ],
            'redis' => [
                'host' => trim($env->get('API_RATE_LIMIT_REDIS_HOST', '127.0.0.1') ?? '127.0.0.1'),
                'port' => $env->integer('API_RATE_LIMIT_REDIS_PORT', 6379) ?? 6379,
                'timeout' => 1.5,
                'password' => $env->get('API_RATE_LIMIT_REDIS_PASSWORD', '') ?? '',
                'database' => $env->integer('API_RATE_LIMIT_REDIS_DATABASE', 0) ?? 0,
                'prefix' => trim($env->get('API_RATE_LIMIT_REDIS_PREFIX', 'gouveatech:rate-limit:v1:') ?? 'gouveatech:rate-limit:v1:'),
                'no_eviction_guaranteed' => $env->boolean('API_RATE_LIMIT_REDIS_NO_EVICTION', false) ?? false,
            ],
        ],
        'tokens' => [
            'driver' => $tokensDriver,
            'table_prefix' => trim($env->get('API_TOKENS_TABLE_PREFIX', 'gta_') ?? 'gta_'),
            'sqlite_path' => trim($env->get('API_TOKENS_SQLITE_PATH', $root . '/storage/tokens.sqlite') ?? ''),
            'allow_env_fallback' => $allowEnvTokens,
            'mysql' => [
                'host' => trim($env->get('API_TOKENS_MYSQL_HOST', '') ?? ''),
                'port' => $env->integer('API_TOKENS_MYSQL_PORT', 3306) ?? 3306,
                'database' => trim($env->get('API_TOKENS_MYSQL_DATABASE', '') ?? ''),
                'username' => $env->get('API_TOKENS_MYSQL_USERNAME', '') ?? '',
                'password' => $env->get('API_TOKENS_MYSQL_PASSWORD', '') ?? '',
                'charset' => trim($env->get('API_TOKENS_MYSQL_CHARSET', 'utf8mb4') ?? 'utf8mb4'),
            ],
        ],
        'tokens_raw' => $env->get('API_TOKENS', '') ?? '',
    ];
};
