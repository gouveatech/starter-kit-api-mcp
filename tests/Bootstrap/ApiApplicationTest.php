<?php

declare(strict_types=1);

namespace Tests\Bootstrap;

use App\Bootstrap\ApiApplication;
use GouveaTech\Core\Environment\Environment;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ApiApplicationTest extends TestCase
{
    public function testPublicEndpointsReturnJsonAndSecurityHeaders(): void
    {
        $root = dirname(__DIR__, 2);
        $app = ApiApplication::create($root, new Environment([
            'APP_NAME' => 'API Test',
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'API_RATE_LIMIT_DRIVER' => 'memory',
        ]));

        try {
            $health = $app->handle(new ServerRequest('GET', '/health'));
            self::assertSame(200, $health->getStatusCode());
            self::assertStringContainsString('application/json', $health->getHeaderLine('Content-Type'));
            self::assertSame('nosniff', $health->getHeaderLine('X-Content-Type-Options'));
            self::assertSame('no-store', $health->getHeaderLine('Cache-Control'));
            self::assertSame(['status' => 'ok'], $this->decode((string) $health->getBody()));

            $status = $app->handle(new ServerRequest('GET', '/api/v1/status'));
            self::assertSame(200, $status->getStatusCode());
            $statusBody = $this->decode((string) $status->getBody());
            self::assertSame('API Test', $statusBody['name']);
            self::assertSame('stdio', $statusBody['mcpTransport']);

            $notFound = $app->handle(new ServerRequest('GET', '/nao-existe'));
            self::assertSame(404, $notFound->getStatusCode());
            self::assertStringContainsString('application/json', $notFound->getHeaderLine('Content-Type'));
            $error = $this->decode((string) $notFound->getBody());
            self::assertIsArray($error['error']);
            self::assertSame('not_found', $error['error']['code']);
        } finally {
            $app->shutdown();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
