<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Bootstrap\ApiApplication;
use GouveaTech\Core\Environment\Environment;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ApiAuthAndValidationTest extends TestCase
{
    private const READER_TOKEN = 'tok-reader-synthetic-123';
    private const WRITER_TOKEN = 'tok-writer-synthetic-456';

    public function testProtectedEndpointsEnforceBearerTokenScopesAndTenantIsolation(): void
    {
        $app = $this->createApp([
            'API_TOKENS' => self::READER_TOKEN . '|svc-a|tenant-alpha|api:read;' . self::WRITER_TOKEN . '|svc-b|tenant-beta|api:read,items:write',
        ]);

        try {
            // Sem token -> 401
            $unauth = $app->handle(new ServerRequest('GET', '/api/v1/me'));
            self::assertSame(401, $unauth->getStatusCode());
            self::assertSame('Bearer', $unauth->getHeaderLine('WWW-Authenticate'));

            // Token inválido -> 401
            $wrong = $app->handle(new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer invalid']));
            self::assertSame(401, $wrong->getStatusCode());

            // Tenant alpha autenticado -> 200 com escopo e tenant corretos
            $meAlpha = $app->handle(new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . self::READER_TOKEN]));
            self::assertSame(200, $meAlpha->getStatusCode());
            $alphaBody = $this->decode((string) $meAlpha->getBody());
            self::assertSame('tenant-alpha', $alphaBody['tenantId']);
            self::assertSame('svc-a', $alphaBody['principal']);
            self::assertStringNotContainsString(self::READER_TOKEN, (string) $meAlpha->getBody());

            // Tenant alpha sem escopo items:write -> 403
            $forbidden = $app->handle(new ServerRequest(
                'POST',
                '/api/v1/items/validate',
                ['Authorization' => 'Bearer ' . self::READER_TOKEN, 'Content-Type' => 'application/json'],
                '{"name":"Produto","email":"a@b.com","quantity":2}',
            ));
            self::assertSame(403, $forbidden->getStatusCode());

            // JSON inválido -> 400
            $badJson = $app->handle(new ServerRequest(
                'POST',
                '/api/v1/items/validate',
                ['Authorization' => 'Bearer ' . self::WRITER_TOKEN, 'Content-Type' => 'application/json'],
                '{invalido',
            ));
            self::assertSame(400, $badJson->getStatusCode());

            // Validação falha -> 422
            $invalidPayload = $app->handle(new ServerRequest(
                'POST',
                '/api/v1/items/validate',
                ['Authorization' => 'Bearer ' . self::WRITER_TOKEN, 'Content-Type' => 'application/json'],
                '{"name":"A","email":"nao-email","quantity":0}',
            ));
            self::assertSame(422, $invalidPayload->getStatusCode());
            $errBody = $this->decode((string) $invalidPayload->getBody());
            self::assertIsArray($errBody['error']);
            self::assertSame('validation_failed', $errBody['error']['code']);

            // Payload válido no tenant beta -> 200
            $valid = $app->handle(new ServerRequest(
                'POST',
                '/api/v1/items/validate',
                ['Authorization' => 'Bearer ' . self::WRITER_TOKEN, 'Content-Type' => 'application/json'],
                '{"name":"Produto OK","email":"contato@gouveatech.com.br","quantity":5}',
            ));
            self::assertSame(200, $valid->getStatusCode());
            $validBody = $this->decode((string) $valid->getBody());
            self::assertTrue($validBody['valid']);
            self::assertSame('tenant-beta', $validBody['tenantId']);
        } finally {
            $app->shutdown();
        }
    }

    public function testRateLimitReturns429JsonWhenExceeded(): void
    {
        $app = $this->createApp([
            'API_RATE_LIMIT_MAX' => '2',
            'API_RATE_LIMIT_WINDOW' => '60',
        ]);

        try {
            $r1 = $app->handle(new ServerRequest('GET', '/health', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.1']));
            $r2 = $app->handle(new ServerRequest('GET', '/health', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.1']));
            $r3 = $app->handle(new ServerRequest('GET', '/health', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.1']));

            self::assertSame(200, $r1->getStatusCode());
            self::assertSame(200, $r2->getStatusCode());
            self::assertSame(429, $r3->getStatusCode());
            self::assertNotSame('', $r3->getHeaderLine('Retry-After'));
            self::assertStringContainsString('application/json', $r3->getHeaderLine('Content-Type'));
            $body = $this->decode((string) $r3->getBody());
            self::assertIsArray($body['error']);
            self::assertSame('rate_limited', $body['error']['code']);
        } finally {
            $app->shutdown();
        }
    }

    /**
     * @param array<string, string> $overrides
     */
    private function createApp(array $overrides): ApiApplication
    {
        return ApiApplication::create(
            dirname(__DIR__, 2),
            new Environment(array_merge([
                'APP_NAME' => 'API Test',
                'APP_ENV' => 'testing',
                'APP_DEBUG' => 'false',
                'API_RATE_LIMIT_DRIVER' => 'memory',
                'API_TOKENS_DRIVER' => 'env',
            ], $overrides)),
        );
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
