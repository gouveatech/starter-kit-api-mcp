<?php

declare(strict_types=1);

namespace Tests\Mcp;

use App\Mcp\McpApplicationFactory;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\McpServer\Contract\ServerInterface;
use GouveaTech\McpServer\Protocol\JsonRpcError;
use GouveaTech\McpServer\Server\McpServer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class McpIntegrationTest extends TestCase
{
    public function testUsesReusableMcpServerAndNeverLeaksTokens(): void
    {
        $secretToken = 'super-secret-api-token-xyz';
        $server = McpApplicationFactory::create(
            dirname(__DIR__, 2),
            new Environment([
                'APP_NAME' => 'Starter API/MCP',
                'APP_ENV' => 'testing',
                'API_TOKENS' => $secretToken . '|svc|tenant-1|api:read',
            ]),
        );

        self::assertInstanceOf(ServerInterface::class, $server);
        self::assertInstanceOf(McpServer::class, $server);

        $reflection = new ReflectionClass($server);
        $fileName = str_replace('\\', '/', (string) $reflection->getFileName());
        self::assertStringContainsString('/vendor/gouveatech/mcp-server/src/Server/McpServer.php', $fileName);

        // Antes de initialize -> -32600
        $beforeInit = $this->decode($server->handleRawMessage('{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($beforeInit, 'error')['code']);

        // Handshake
        $init = $this->decode($server->handleRawMessage('{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}'));
        self::assertSame('2025-06-18', $this->arrayValue($init, 'result')['protocolVersion']);

        // tools/list
        $list = $this->decode($server->handleRawMessage('{"jsonrpc":"2.0","id":3,"method":"tools/list"}'));
        /** @var list<array<string, mixed>> $tools */
        $tools = $this->arrayValue($list, 'result')['tools'];
        self::assertCount(2, $tools);
        foreach ($tools as $tool) {
            self::assertTrue($this->arrayValue($tool, 'annotations')['readOnlyHint']);
            self::assertFalse($this->arrayValue($tool, 'annotations')['destructiveHint']);
        }

        // api_health não expõe tokens
        $healthRaw = $server->handleRawMessage('{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"api_health","arguments":{}}}');
        self::assertNotNull($healthRaw);
        self::assertStringNotContainsString($secretToken, $healthRaw);
        $health = $this->decode($healthRaw);
        self::assertSame('ok', $this->arrayValue($this->arrayValue($health, 'result'), 'structuredContent')['status']);

        // api_list_endpoints com filtro
        $endpoints = $this->decode($server->handleRawMessage('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"api_list_endpoints","arguments":{"auth":"bearer"}}}'));
        self::assertSame(2, $this->arrayValue($this->arrayValue($endpoints, 'result'), 'structuredContent')['count']);

        // Filtro inválido -> -32602
        $badFilter = $this->decode($server->handleRawMessage('{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"api_list_endpoints","arguments":{"auth":"admin"}}}'));
        self::assertSame(JsonRpcError::INVALID_PARAMS, $this->arrayValue($badFilter, 'error')['code']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(?string $json): array
    {
        self::assertNotNull($json);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function arrayValue(array $data, string $key): array
    {
        self::assertArrayHasKey($key, $data);
        self::assertIsArray($data[$key]);
        /** @var array<string, mixed> $value */
        $value = $data[$key];

        return $value;
    }
}
