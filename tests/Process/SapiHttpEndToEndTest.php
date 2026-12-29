<?php

declare(strict_types=1);

namespace Tests\Process;

use App\Http\Security\PdoTokenRepository;
use App\Infrastructure\Database\PdoConnectionFactory;
use GouveaTech\RateLimiter\Store\PdoRateLimitStore;
use GouveaTech\Security\Http\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SapiHttpEndToEndTest extends TestCase
{
    public function testRealHttpKeepsSapiErrorsInTheJsonContractAndRecovers(): void
    {
        $root = dirname(__DIR__, 2);
        $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'api-mcp-sapi-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($work, 0700));
        $ratePath = $work . '/rate.sqlite';
        $tokenPath = $work . '/tokens.sqlite';
        $router = $work . '/fixture.php';
        $process = null;
        try {
            $token = self::initializeFixture($ratePath, $tokenPath);
            // Force an unexpected factory error in a request made only to the test server.
            $fixture = <<<'PHP'
                <?php
                if (($_SERVER['REQUEST_URI'] ?? '') === '/__sapi_error_fixture') {
                    $_COOKIE = null;
                }
                PHP;
            file_put_contents($router, $fixture . "\nrequire " . var_export($root . '/public/index.php', true) . ";\n");

            $address = self::loopbackAddress();
            $sink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = proc_open([
                PHP_BINARY, '-d', 'display_errors=1', '-d', 'html_errors=1', '-d', 'post_max_size=8M',
                '-S', $address, '-t', 'public', str_replace('\\', '/', $router),
            ], [0 => ['pipe', 'r'], 1 => ['file', $sink, 'a'], 2 => ['file', $sink, 'a']], $pipes, $root,
                array_replace(getenv(), [
                    'APP_ENV' => 'production',
                    'APP_DEBUG' => 'false',
                    'API_RATE_LIMIT_DRIVER' => 'sqlite',
                    'API_RATE_LIMIT_SQLITE_PATH' => $ratePath,
                    'API_RATE_LIMIT_TABLE_PREFIX' => 'gtr_',
                    'API_RATE_LIMIT_MAX' => '60',
                    'API_TOKENS_DRIVER' => 'sqlite',
                    'API_TOKENS_SQLITE_PATH' => $tokenPath,
                    'API_TOKENS_TABLE_PREFIX' => 'gta_',
                    'API_ALLOW_ENV_TOKENS' => 'false',
                    'API_TOKENS' => '',
                ]));
            self::assertIsResource($process);
            fclose($pipes[0]);
            self::waitForServer($address);

            $endpoint = 'http://' . $address . '/api/v1/items/validate';
            $valid = '{"name":"Example","email":"fixture@example.invalid","quantity":2}';
            self::assertError(self::request($endpoint, '{invalido', $token), 400, 'bad_request');
            $response = self::request($endpoint, $valid, $token);
            self::assertSame(200, $response['status']);
            self::assertStringContainsString('"valid":true', $response['body']);
            self::assertStringContainsString('"tenantId":"tenant-fixture"', $response['body']);
            self::assertError(self::request($endpoint, $valid), 401, 'unauthorized');

            // Larger than the published SAPI limit (2 MiB), below PHP post_max_size.
            $oversize = '{"name":"' . str_repeat('a', 2_097_152) . '"}';
            self::assertError(self::request($endpoint, $oversize, $token), 413, 'payload_too_large');
            self::assertError(self::request('http://' . $address . '/__sapi_error_fixture', null), 500, 'internal_error');
            self::assertSame(200, self::request($endpoint, $valid, $token)['status']);
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach ([$router, $ratePath, $ratePath . '-wal', $ratePath . '-shm',
                $tokenPath, $tokenPath . '-wal', $tokenPath . '-shm'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    }

    private static function initializeFixture(string $ratePath, string $tokenPath): string
    {
        (new PdoRateLimitStore(PdoConnectionFactory::sqlite($ratePath)))->createSchema();
        $tokens = new PdoTokenRepository(PdoConnectionFactory::sqlite($tokenPath));
        $tokens->createSchema();

        return $tokens->issue('fixture', 'tenant-fixture', ['items:write'])->plainTextToken;
    }

    private static function loopbackAddress(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        try {
            $address = stream_socket_get_name($socket, false);
            self::assertIsString($address);

            return $address;
        } finally {
            fclose($socket);
        }
    }

    private static function waitForServer(string $address): void
    {
        $deadline = microtime(true) + 10;
        do {
            $socket = @stream_socket_client('tcp://' . $address, timeout: 0.1);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(25_000);
        } while (microtime(true) < $deadline);

        self::fail('The PHP test server did not start on loopback.');
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function request(string $url, ?string $body, ?string $token = null): array
    {
        $headers = $body === null ? [] : ['Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $context = stream_context_create(['http' => [
            'method' => $body === null ? 'GET' : 'POST',
            'header' => $headers,
            'content' => $body ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 8,
        ]]);
        $stream = fopen($url, 'rb', false, $context);
        self::assertIsResource($stream);
        try {
            $lines = stream_get_meta_data($stream)['wrapper_data'] ?? null;
            self::assertIsArray($lines);
            $statusLine = $lines[0] ?? null;
            self::assertIsString($statusLine);
            if (preg_match('/^HTTP\/\S+ (\d{3})\b/', $statusLine, $match) !== 1) {
                self::fail('The test server returned an invalid HTTP status line.');
            }
            $responseHeaders = [];
            foreach (array_slice($lines, 1) as $line) {
                if (is_string($line) && str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower($name)] = trim($value);
                }
            }
            $payload = stream_get_contents($stream);
            self::assertIsString($payload);

            return ['status' => (int) $match[1], 'headers' => $responseHeaders, 'body' => $payload];
        } finally {
            fclose($stream);
        }
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function assertError(array $response, int $status, string $code): void
    {
        $contentType = $response['headers']['content-type'] ?? '';
        $containsTrace = stripos($response['body'], 'stack trace') !== false;
        $loadError = stripos($response['body'], 'failed opening required') !== false;
        self::assertSame($status, $response['status'], $contentType
            . '; stack trace=' . ($containsTrace ? 'yes' : 'no')
            . '; PHP file loading error=' . ($loadError ? 'yes' : 'no'));
        self::assertSame('application/json; charset=utf-8', $contentType);
        self::assertSame('no-store', $response['headers']['cache-control'] ?? '');
        foreach (SecurityHeaders::strictSameOrigin()->toArray() as $name => $value) {
            self::assertSame($value, $response['headers'][strtolower($name)] ?? null);
        }
        self::assertFalse($containsTrace);
        self::assertStringNotContainsString('<', $response['body']);
        self::assertStringNotContainsString('TypeError', $response['body']);
        self::assertStringNotContainsString('SapiRequestFactory', $response['body']);
        $decoded = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['error'] ?? null);
        self::assertSame($code, $decoded['error']['code'] ?? null);
    }
}
