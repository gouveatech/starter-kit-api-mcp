<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Bootstrap\Settings;
use App\Http\EndpointCatalog;
use App\Mcp\Tools\ApiHealthTool;
use App\Mcp\Tools\ListApiEndpointsTool;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\McpServer\Protocol\ServerInfo;
use GouveaTech\McpServer\Registry\InMemoryToolRegistry;
use GouveaTech\McpServer\Server\McpServer;

/** Compõe o servidor MCP local usando exclusivamente gouveatech/mcp-server. */
final class McpApplicationFactory
{
    public static function create(string $root, Environment $environment): McpServer
    {
        $config = Settings::load($root, $environment);
        $catalog = new EndpointCatalog();

        $serverName = $config->string('mcp.server_name') ?? 'gouveatech-api-mcp-starter';
        $serverVersion = $config->string('mcp.server_version') ?? '0.1.0';

        $registry = new InMemoryToolRegistry([
            new ApiHealthTool($config, $catalog),
            new ListApiEndpointsTool($catalog),
        ]);

        return new McpServer(
            new ServerInfo(
                $serverName,
                $serverVersion,
                'Starter Kit API/MCP GouveaTech (P1). Apenas ferramentas MCP de consulta somente leitura via stdio.',
            ),
            $registry,
        );
    }
}
