<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Bootstrap\ApiApplication;
use App\Http\Security\ApiAuthorizationGuard;
use App\Http\Security\AuthenticatedClient;
use App\Http\Security\PdoTokenRepository;
use App\Infrastructure\Database\PdoConnectionFactory;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Multitenant\TenantId;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class AuthorizationAndMultitenancyTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-api-mcp-mt-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0770, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testTenantHeaderAndPayloadSpoofingAreRejectedWith403(): void
    {
        $tokensDb = $this->tempDir . DIRECTORY_SEPARATOR . 'tokens.sqlite';
        $pdo = PdoConnectionFactory::sqlite($tokensDb);
        $repo = new PdoTokenRepository($pdo, 'gta_');
        $repo->createSchema();
        $alpha = $repo->issue('svc-alpha', 'tenant-alpha', ['api:read', 'items:write']);
        $beta = $repo->issue('svc-beta', 'tenant-beta', ['api:read']);

        $app = ApiApplication::create(dirname(__DIR__, 2), new Environment([
            'APP_NAME' => 'API MT Test',
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'API_RATE_LIMIT_DRIVER' => 'memory',
            'API_TOKENS_DRIVER' => 'sqlite',
            'API_TOKENS_SQLITE_PATH' => $tokensDb,
            'API_ALLOW_ENV_TOKENS' => 'false',
        ]));

        try {
            // Spoofing via cabeçalho X-Tenant-Id -> 403 sem vazar o tenant real
            $spoofHeader = $app->handle(new ServerRequest('GET', '/api/v1/me', [
                'Authorization' => 'Bearer ' . $alpha->plainTextToken,
                'X-Tenant-Id' => 'tenant-beta',
            ]));
            self::assertSame(403, $spoofHeader->getStatusCode());
            $spoofBody = (string) $spoofHeader->getBody();
            self::assertStringContainsString('tenant_mismatch', $spoofBody);
            self::assertStringNotContainsString('tenant-alpha', $spoofBody);
            self::assertStringNotContainsString($alpha->plainTextToken, $spoofBody);

            // Mesmo tenant no cabeçalho -> 200
            $sameHeader = $app->handle(new ServerRequest('GET', '/api/v1/me', [
                'Authorization' => 'Bearer ' . $alpha->plainTextToken,
                'X-Tenant-Id' => 'tenant-alpha',
            ]));
            self::assertSame(200, $sameHeader->getStatusCode());

            // Spoofing via payload JSON tenantId -> 403
            $spoofPayload = $app->handle(new ServerRequest(
                'POST',
                '/api/v1/items/validate',
                [
                    'Authorization' => 'Bearer ' . $alpha->plainTextToken,
                    'Content-Type' => 'application/json',
                ],
                '{"tenantId":"tenant-beta","name":"Item","email":"a@b.com","quantity":1}',
            ));
            self::assertSame(403, $spoofPayload->getStatusCode());
            self::assertStringContainsString('tenant_mismatch', (string) $spoofPayload->getBody());

            // Tenant beta sem escopo items:write -> 403 forbidden
            $noScope = $app->handle(new ServerRequest(
                'POST',
                '/api/v1/items/validate',
                [
                    'Authorization' => 'Bearer ' . $beta->plainTextToken,
                    'Content-Type' => 'application/json',
                ],
                '{"name":"Item","email":"a@b.com","quantity":1}',
            ));
            self::assertSame(403, $noScope->getStatusCode());
            self::assertStringContainsString('forbidden', (string) $noScope->getBody());
        } finally {
            $app->shutdown();
        }
    }

    public function testEnvTokensAreDisabledByDefaultInProduction(): void
    {
        $app = ApiApplication::create(dirname(__DIR__, 2), new Environment([
            'APP_NAME' => 'API Prod Test',
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'API_RATE_LIMIT_DRIVER' => 'sqlite',
            'API_RATE_LIMIT_SQLITE_PATH' => $this->tempDir . DIRECTORY_SEPARATOR . 'rl.sqlite',
            'API_TOKENS_DRIVER' => 'sqlite',
            'API_TOKENS_SQLITE_PATH' => $this->tempDir . DIRECTORY_SEPARATOR . 'missing.sqlite',
            'API_TOKENS' => 'tok-prod-legacy|svc|tenant-alpha|api:read',
        ]));

        // Cria apenas schema do rate limit para isolar o teste de auth
        $pdo = PdoConnectionFactory::sqlite($this->tempDir . DIRECTORY_SEPARATOR . 'rl.sqlite');
        (new \GouveaTech\RateLimiter\Store\PdoRateLimitStore($pdo, 'gtr_', true));

        try {
            $resp = $app->handle(new ServerRequest('GET', '/api/v1/me', [
                'Authorization' => 'Bearer tok-prod-legacy',
            ]));
            self::assertSame(401, $resp->getStatusCode());
        } finally {
            $app->shutdown();
        }
    }

    public function testExplicitLegacyDriverRespectsDisabledFallback(): void
    {
        $ratePath = $this->tempDir . DIRECTORY_SEPARATOR . 'legacy-rate.sqlite';
        $pdo = PdoConnectionFactory::sqlite($ratePath);
        (new \GouveaTech\RateLimiter\Store\PdoRateLimitStore($pdo))->createSchema();
        $app = ApiApplication::create(dirname(__DIR__, 2), new Environment([
            'APP_ENV' => 'production',
            'API_RATE_LIMIT_SQLITE_PATH' => $ratePath,
            'API_TOKENS_DRIVER' => 'env',
            'API_ALLOW_ENV_TOKENS' => 'false',
            'API_TOKENS' => 'synthetic-legacy|svc|tenant-alpha|api:read',
        ]));
        try {
            $response = $app->handle(new ServerRequest('GET', '/api/v1/me', [
                'Authorization' => 'Bearer synthetic-legacy',
            ]));
            self::assertSame(401, $response->getStatusCode());
        } finally {
            $app->shutdown();
        }
    }

    public function testAuthorizationGuardBlocksCrossTenantResources(): void
    {
        $guard = new ApiAuthorizationGuard();
        $client = AuthenticatedClient::fromStringTenant('svc-alpha', 'tenant-alpha', ['api:read'], 'tok_1');

        self::assertTrue($guard->authorize($client, 'api:read', TenantId::fromText('tenant-alpha'))->isGranted());
        self::assertFalse($guard->authorize($client, 'api:read', TenantId::fromText('tenant-beta'))->isGranted());
        self::assertFalse($guard->authorize($client, 'items:write', TenantId::fromText('tenant-alpha'))->isGranted());
        self::assertFalse($guard->assertTenantMatches($client, 'tenant-beta'));
        self::assertTrue($guard->assertTenantMatches($client, 'tenant-alpha'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
