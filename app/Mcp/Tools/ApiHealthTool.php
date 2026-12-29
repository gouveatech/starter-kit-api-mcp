<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\EndpointCatalog;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;

/** Ferramenta MCP somente leitura: estado seguro da aplicação sem expor segredos ou tokens. */
final class ApiHealthTool implements ToolInterface
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly EndpointCatalog $catalog,
    ) {
    }

    public function name(): string
    {
        return 'api_health';
    }

    public function description(): string
    {
        return 'Retorna estado operacional não sensível da API (nome, ambiente, status e quantidade de endpoints).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            'additionalProperties' => false,
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return ToolAnnotations::readOnly();
    }

    public function execute(array $arguments): ToolResult
    {
        ParameterValidator::rejectUnknownKeys($arguments, []);

        return ToolResult::fromData([
            'status' => 'ok',
            'name' => $this->config->string('app.name') ?? 'GouveaTech API/MCP Starter Kit',
            'environment' => $this->config->string('app.env') ?? 'production',
            'endpointsCount' => count($this->catalog->all()),
            'mcpTransport' => 'stdio',
        ]);
    }
}
