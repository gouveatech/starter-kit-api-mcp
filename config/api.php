<?php

declare(strict_types=1);

use GouveaTech\Core\Environment\Environment;

return static function (Environment $env): array {
    $max = $env->integer('API_RATE_LIMIT_MAX', 60) ?? 60;
    $window = $env->integer('API_RATE_LIMIT_WINDOW', 60) ?? 60;

    return [
        'rate_limit' => [
            'max' => max(1, $max),
            'window' => max(1, $window),
        ],
        'tokens_raw' => $env->get('API_TOKENS', '') ?? '',
    ];
};
