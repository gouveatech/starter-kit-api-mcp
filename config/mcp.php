<?php

declare(strict_types=1);

use GouveaTech\Core\Environment\Environment;

return static function (Environment $env): array {
    return [
        'server_name' => $env->get('MCP_SERVER_NAME', 'gouveatech-api-mcp-starter') ?? 'gouveatech-api-mcp-starter',
        'server_version' => $env->get('MCP_SERVER_VERSION', '0.1.0') ?? '0.1.0',
    ];
};
