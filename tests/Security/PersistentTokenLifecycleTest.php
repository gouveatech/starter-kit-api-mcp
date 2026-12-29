<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Bootstrap\ApiApplication;
use App\Http\Security\CompositeTokenAuthenticator;
use App\Http\Security\PdoTokenRepository;
use App\Http\Security\TokenStore;
use App\Infrastructure\Database\PdoConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Core\Environment\Environment;
use InvalidArgumentException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class PersistentTokenLifecycleTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-api-mcp-tok-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0770, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testTokenIssuanceStoresOnlyHashAndLifecycleEnforcesExpiryRotationAndRevocation(): void
    {
        $dbPath = $this->tempDir . DIRECTORY_SEPARATOR . 'tokens.sqlite';
        $pdo = PdoConnectionFactory::sqlite($dbPath);
        $repo = new PdoTokenRepository($pdo, 'gta_');
        $repo->createSchema();

        $now = new DateTimeImmutable('2026-12-29T12:00:00Z');
        $issued = $repo->issue(
            principal: 'svc-orders',
            tenantId: 'tenant-alpha',
            scopes: ['api:read', 'items:write'],
            expiresAt: $now->modify('+1 hour'),
            metadata: ['note' => 'Teste', 'secret' => 'nao-persistir'],
            now: $now,
        );

        // Segredo criptográfico nunca aparece em texto puro no banco nem em debugInfo
        self::assertStringStartsWith('gtapi_', $issued->plainTextToken);
        self::assertGreaterThanOrEqual(70, strlen($issued->plainTextToken));
        self::assertArrayNotHasKey('secret', $issued->record->metadata);
        self::assertStringNotContainsString($issued->plainTextToken, print_r($issued, true));
        self::assertStringNotContainsString($issued->record->tokenHash, (string) json_encode($issued->record->toPublicArray()));

        $stmt = $pdo->query('SELECT token_hash FROM gta_api_tokens WHERE id = ' . $pdo->quote($issued->record->id));
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $rawDbHash = $stmt->fetchColumn();
        self::assertSame(hash('sha256', $issued->plainTextToken), $rawDbHash);
        self::assertNotSame($issued->plainTextToken, $rawDbHash);

        // Válido antes da expiração
        self::assertNotNull($repo->authenticate($issued->plainTextToken, $now->modify('+30 minutes')));
        // Inválido após a expiração
        self::assertNull($repo->authenticate($issued->plainTextToken, $now->modify('+2 hours')));

        // Rotação: revoga o anterior e emite novo com mesmo principal/tenant/escopos
        $rotated = $repo->rotate($issued->record->id, $now->modify('+2 hours'), $now->modify('+10 minutes'));
        self::assertSame('svc-orders', $rotated->record->principal);
        self::assertSame('tenant-alpha', $rotated->record->tenantId);
        self::assertSame(['api:read', 'items:write'], $rotated->record->scopes);
        self::assertSame($issued->record->id, $rotated->record->metadata['rotatedFrom'] ?? null);
        self::assertNull($repo->authenticate($issued->plainTextToken, $now->modify('+15 minutes')));
        self::assertNotNull($repo->authenticate($rotated->plainTextToken, $now->modify('+15 minutes')));

        // Revogação direta
        self::assertTrue($repo->revoke($rotated->record->id, $now->modify('+20 minutes')));
        self::assertNull($repo->authenticate($rotated->plainTextToken, $now->modify('+25 minutes')));

        // Escopo wildcard é recusado por PermissionName
        $this->expectException(InvalidArgumentException::class);
        $repo->issue('svc-bad', 'tenant-alpha', ['*']);
    }

    public function testRevokedPersistentCredentialStaysInvalidWithLegacyModeEnabled(): void
    {
        $repo = new PdoTokenRepository(PdoConnectionFactory::sqlite(':memory:'));
        $repo->createSchema();
        $issued = $repo->issue('fixture', 'tenant-alpha', ['api:read']);
        $legacy = new TokenStore($issued->plainTextToken . '|fixture|tenant-alpha|api:read');
        $authenticator = new CompositeTokenAuthenticator($repo, $legacy);
        self::assertNotNull($authenticator->authenticate($issued->plainTextToken));
        self::assertTrue($repo->revoke($issued->record->id));
        self::assertNull($authenticator->authenticate($issued->plainTextToken));
    }

    public function testFailedRotationRetainsOriginalTokenAndRejectsAmbientTransaction(): void
    {
        $pdo = PdoConnectionFactory::sqlite(':memory:');
        $repo = new PdoTokenRepository($pdo);
        $repo->createSchema();
        $original = $repo->issue('fixture', 'tenant-alpha', ['api:read']);
        $pdo->exec("CREATE TRIGGER reject_token_insert BEFORE INSERT ON gta_api_tokens "
            . "BEGIN SELECT RAISE(ABORT, 'synthetic insertion failure'); END");

        try {
            $repo->rotate($original->record->id);
            self::fail('Expected token insertion to fail.');
        } catch (\PDOException) {
            self::assertFalse($pdo->inTransaction());
            self::assertNotNull($repo->authenticate($original->plainTextToken));
            self::assertCount(1, $repo->listMetadata());
        }

        $pdo->beginTransaction();
        try {
            $repo->rotate($original->record->id);
            self::fail('Expected the repository to reject the caller-owned transaction.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('transação', $exception->getMessage());
            self::assertTrue($pdo->inTransaction());
            self::assertNotNull($repo->authenticate($original->plainTextToken));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testAdminCliManagesSetupIssueListRotateAndRevokeAndHttpExposesNoAdminRoutes(): void
    {
        $tokensDb = $this->tempDir . DIRECTORY_SEPARATOR . 'cli-tokens.sqlite';
        $rateDb = $this->tempDir . DIRECTORY_SEPARATOR . 'cli-rate.sqlite';
        $envVars = [
            'APP_ENV' => 'production',
            'API_TOKENS_DRIVER' => 'sqlite',
            'API_TOKENS_SQLITE_PATH' => $tokensDb,
            'API_RATE_LIMIT_DRIVER' => 'sqlite',
            'API_RATE_LIMIT_SQLITE_PATH' => $rateDb,
            'API_ALLOW_ENV_TOKENS' => 'false',
        ];

        $setup = $this->runCli(['setup'], $envVars);
        self::assertTrue($setup['ok']);

        $futureExpiry = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d\TH:i:s\Z');
        $issued = $this->runCli([
            'token:issue',
            '--principal=svc-cli',
            '--tenant=tenant-omega',
            '--scopes=api:read',
            '--expires=' . $futureExpiry,
        ], $envVars);
        self::assertTrue($issued['ok']);
        $issuedToken = $issued['token'];
        self::assertIsArray($issuedToken);
        $tokenId = is_string($issuedToken['id'] ?? null) ? $issuedToken['id'] : '';
        $plain1 = is_string($issued['plainTextToken'] ?? null) ? $issued['plainTextToken'] : '';
        self::assertNotSame('', $tokenId);
        self::assertNotSame('', $plain1);

        $listed = $this->runCli(['token:list', '--tenant=tenant-omega'], $envVars);
        self::assertSame(1, $listed['count']);
        self::assertStringNotContainsString($plain1, (string) json_encode($listed));

        $app = ApiApplication::create(dirname(__DIR__, 2), new Environment(array_merge([
            'APP_NAME' => 'API CLI Test',
            'APP_DEBUG' => 'false',
        ], $envVars)));

        try {
            // Token emitido pela CLI funciona
            $ok = $app->handle(new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . $plain1]));
            self::assertSame(200, $ok->getStatusCode());

            // Rotação via CLI
            $rotated = $this->runCli(['token:rotate', '--id=' . $tokenId], $envVars);
            $rotatedToken = $rotated['token'];
            self::assertIsArray($rotatedToken);
            $plain2 = is_string($rotated['plainTextToken'] ?? null) ? $rotated['plainTextToken'] : '';
            $rotatedId = is_string($rotatedToken['id'] ?? null) ? $rotatedToken['id'] : '';
            self::assertNotSame('', $plain2);
            self::assertNotSame('', $rotatedId);

            // Antigo -> 401; novo -> 200
            self::assertSame(401, $app->handle(new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . $plain1]))->getStatusCode());
            self::assertSame(200, $app->handle(new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . $plain2]))->getStatusCode());

            // Revogação via CLI -> 401
            $revoked = $this->runCli(['token:revoke', '--id=' . $rotatedId], $envVars);
            self::assertTrue($revoked['revoked']);
            self::assertSame(401, $app->handle(new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . $plain2]))->getStatusCode());

            // Nenhum endpoint HTTP administrativo existe
            self::assertSame(404, $app->handle(new ServerRequest('POST', '/api/v1/tokens'))->getStatusCode());
            self::assertSame(404, $app->handle(new ServerRequest('POST', '/admin/tokens'))->getStatusCode());
        } finally {
            $app->shutdown();
        }
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $envOverrides
     * @return array<string, mixed>
     */
    private function runCli(array $args, array $envOverrides): array
    {
        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), $envOverrides);
        $process = proc_open(
            array_merge([PHP_BINARY, $root . '/bin/api-admin'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);

        return $decoded;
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
