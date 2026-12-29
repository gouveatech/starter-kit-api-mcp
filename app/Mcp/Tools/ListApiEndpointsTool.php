<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\EndpointCatalog;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;

/** Ferramenta MCP somente leitura: lista o catálogo declarativo de endpoints da API. */
final class ListApiEndpointsTool implements ToolInterface
{
    public function __construct(
        private readonly EndpointCatalog $catalog,
    ) {
    }

    public function name(): string
    {
        return 'api_list_endpoints';
    }

    public function description(): string
    {
        return 'Lista os endpoints HTTP declarados no Starter Kit API/MCP, com filtro opcional por modo de autenticação.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'auth' => [
                    'type' => 'string',
                    'enum' => ['all', 'public', 'bearer'],
                    'description' => 'Filtra endpoints por tipo de autenticação (padrão: all).',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return ToolAnnotations::readOnly();
    }

    public function execute(array $arguments): ToolResult
    {
        ParameterValidator::rejectUnknownKeys($arguments, ['auth']);
        /** @var 'all'|'public'|'bearer' $auth */
        $auth = ParameterValidator::optionalEnum($arguments, 'auth', ['all', 'public', 'bearer'], 'all');
        $endpoints = $this->catalog->filter($auth);

        return ToolResult::fromData([
            'filter' => $auth,
            'count' => count($endpoints),
            'endpoints' => $endpoints,
        ]);
    }
}
