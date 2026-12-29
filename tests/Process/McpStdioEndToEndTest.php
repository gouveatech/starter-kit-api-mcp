<?php

declare(strict_types=1);

namespace Tests\Process;

use PHPUnit\Framework\TestCase;

final class McpStdioEndToEndTest extends TestCase
{
    public function testBinMcpServerHandlesStdioSessionCleanly(): void
    {
        $root = dirname(__DIR__, 2);
        $bin = $root . '/bin/mcp-server';

        $env = array_merge(getenv(), ['API_TOKENS' => 'tok-hidden-e2e|svc|t1|api:read']);
        $process = proc_open(
            [PHP_BINARY, $bin],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process);

        fwrite($pipes[0], "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"initialize\",\"params\":{\"protocolVersion\":\"2025-03-26\"}}\n");
        fwrite($pipes[0], "{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n");
        fwrite($pipes[0], "{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/call\",\"params\":{\"name\":\"api_health\",\"arguments\":{}}}\n");
        fwrite($pipes[0], "{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"tools/call\",\"params\":{\"name\":\"api_list_endpoints\",\"arguments\":{}}}\n");
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', trim($stderr));
        self::assertStringNotContainsString('tok-hidden-e2e', $stdout);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), static fn (string $l): bool => $l !== ''));
        self::assertCount(3, $lines);
    }
}
