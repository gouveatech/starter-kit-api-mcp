<?php

declare(strict_types=1);

namespace Tests\RateLimit;

use App\Bootstrap\ApiApplication;
use App\Infrastructure\Database\PdoConnectionFactory;
use App\Infrastructure\RateLimit\RateLimitStoreFactory;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\RateLimiter\Exception\RateLimitStoreUnavailableException;
use GouveaTech\RateLimiter\Store\FileRateLimitStore;
use GouveaTech\RateLimiter\Store\PdoRateLimitStore;
use GouveaTech\RateLimiter\Store\RateLimitStoreCapabilities;
use GouveaTech\RateLimiter\Store\RateLimitStoreInterface;
use GouveaTech\RateLimiter\Store\RateLimitStoreScope;
use InvalidArgumentException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PersistentRateLimitTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-api-mcp-rl-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0770, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testSqliteRateLimitPersistsAcrossIndependentInstancesAndProcesses(): void
    {
        $dbPath = $this->tempDir . DIRECTORY_SEPARATOR . 'rate-limit.sqlite';
        $pdo = PdoConnectionFactory::sqlite($dbPath);
        $setupStore = new PdoRateLimitStore($pdo, 'gtr_', initializeSchema: false);
        $setupStore->createSchema();
        unset($setupStore, $pdo);

        $env = new Environment([
            'APP_NAME' => 'API RL Test',
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'API_RATE_LIMIT_DRIVER' => 'sqlite',
            'API_RATE_LIMIT_SQLITE_PATH' => $dbPath,
            'API_RATE_LIMIT_MAX' => '2',
            'API_RATE_LIMIT_WINDOW' => '60',
            'API_TOKENS_DRIVER' => 'sqlite',
            'API_TOKENS_SQLITE_PATH' => $this->tempDir . DIRECTORY_SEPARATOR . 'tokens.sqlite',
        ]);

        // Instância 1 consome a 1ª requisição
        $app1 = ApiApplication::create(dirname(__DIR__, 2), $env);
        try {
            $r1 = $app1->handle(new ServerRequest('GET', '/health', [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.10']));
            self::assertSame(200, $r1->getStatusCode());
            self::assertSame('1', $r1->getHeaderLine('X-RateLimit-Remaining'));
        } finally {
            $app1->shutdown();
        }

        // Dois processos disputam a última vaga após a primeira requisição.
        $childScript = sprintf(
            'require %s; $app = App\Bootstrap\ApiApplication::create(%s, new GouveaTech\Core\Environment\Environment(%s)); try { $r = $app->handle(new Nyholm\Psr7\ServerRequest("GET", "/health", [], null, "1.1", ["REMOTE_ADDR" => "192.0.2.10"])); echo $r->getStatusCode(); } finally { $app->shutdown(); }',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export(dirname(__DIR__, 2), true),
            var_export([
                'APP_NAME' => 'API RL Test',
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'API_RATE_LIMIT_DRIVER' => 'sqlite',
                'API_RATE_LIMIT_SQLITE_PATH' => $dbPath,
                'API_RATE_LIMIT_MAX' => '2',
                'API_RATE_LIMIT_WINDOW' => '60',
                'API_TOKENS_DRIVER' => 'sqlite',
                'API_TOKENS_SQLITE_PATH' => $this->tempDir . DIRECTORY_SEPARATOR . 'tokens.sqlite',
            ], true),
        );

        $children = [];
        for ($i = 0; $i < 2; ++$i) {
            $process = proc_open(
                [PHP_BINARY, '-r', $childScript],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2),
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $children[] = [$process, $pipes[1], $pipes[2]];
        }
        $responses = [];
        foreach ($children as [$process, $stdout, $stderr]) {
            $responses[] = trim((string) stream_get_contents($stdout));
            $error = trim((string) stream_get_contents($stderr));
            fclose($stdout);
            fclose($stderr);
            self::assertSame(0, proc_close($process), $error);
        }
        sort($responses);
        self::assertContains($responses, [['200', '429'], ['200', '503']]);

        // Instância 2 deve receber 429 porque o limite=2 já foi atingido entre processos
        $app2 = ApiApplication::create(dirname(__DIR__, 2), $env);
        try {
            $r3 = $app2->handle(new ServerRequest('GET', '/health', [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.10']));
            self::assertSame(429, $r3->getStatusCode());
            self::assertNotSame('', $r3->getHeaderLine('Retry-After'));
        } finally {
            $app2->shutdown();
        }
    }

    public function testPruneRemovesExpiredRecordsInSqliteAndFileStores(): void
    {
        $dbPath = $this->tempDir . DIRECTORY_SEPARATOR . 'prune.sqlite';
        $pdo = PdoConnectionFactory::sqlite($dbPath);
        $pdoStore = new PdoRateLimitStore($pdo, 'gtr_', initializeSchema: false);
        $pdoStore->createSchema();

        $expiredKey = hash('sha256', 'expired-key');
        $stmt = $pdo->prepare('INSERT INTO gtr_rate_limits (rate_key, payload, expires_at) VALUES (:key, :payload, :expires)');
        $stmt->execute([
            'key' => $expiredKey,
            'payload' => '{"version":1}',
            'expires' => time() - 120,
        ]);

        self::assertSame(1, RateLimitStoreFactory::prune($pdoStore, 100));

        $fileDir = $this->tempDir . DIRECTORY_SEPARATOR . 'file-store';
        mkdir($fileDir, 0770, true);
        $fileStore = new FileRateLimitStore($fileDir);
        $expiredStatePath = $fileDir . DIRECTORY_SEPARATOR . $expiredKey . '.state';
        file_put_contents($expiredStatePath, (string) json_encode([
            'format' => 1,
            'expiresAt' => time() - 120,
            'value' => base64_encode('old'),
        ]));

        self::assertSame(1, RateLimitStoreFactory::prune($fileStore, 100));
        self::assertFileDoesNotExist($expiredStatePath);
    }

    public function testUnavailableBackendFailsClosedWith503WithoutLeakingDetails(): void
    {
        $failingStore = new class () implements RateLimitStoreInterface {
            public function transact(string $key, callable $operation): mixed
            {
                throw new RateLimitStoreUnavailableException('pdo_connection_unavailable');
            }

            public function capabilities(): RateLimitStoreCapabilities
            {
                return new RateLimitStoreCapabilities(RateLimitStoreScope::HOST, true);
            }
        };

        $app = ApiApplication::create(
            dirname(__DIR__, 2),
            new Environment([
                'APP_NAME' => 'API RL Fail',
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'API_RATE_LIMIT_DRIVER' => 'sqlite',
            ]),
            rateLimitStore: $failingStore,
        );

        try {
            $response = $app->handle(new ServerRequest('GET', '/health'));
            self::assertSame(503, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringContainsString('rate_limit_unavailable', $body);
            self::assertStringNotContainsString('pdo_connection_unavailable', $body);
        } finally {
            $app->shutdown();
        }
    }

    public function testRateLimitConnectionFailureReturnsSanitized503(): void
    {
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'private-backend-fixture';
        file_put_contents($file, 'not a directory');
        $app = ApiApplication::create(dirname(__DIR__, 2), new Environment([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'API_RATE_LIMIT_DRIVER' => 'sqlite',
            'API_RATE_LIMIT_SQLITE_PATH' => $file . DIRECTORY_SEPARATOR . 'rate.sqlite',
        ]));
        try {
            $response = $app->handle(new ServerRequest('GET', '/health'));
            self::assertSame(503, $response->getStatusCode());
            self::assertStringContainsString('rate_limit_unavailable', (string) $response->getBody());
            self::assertStringNotContainsString('private-backend-fixture', (string) $response->getBody());
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        } finally {
            $app->shutdown();
        }
    }

    public function testProductionRejectsNonPersistentSqliteConfiguration(): void
    {
        $this->expectException(RuntimeException::class);
        RateLimitStoreFactory::create(new ConfigRepository([
            'app' => ['env' => 'production'],
            'api' => ['rate_limit' => ['driver' => 'sqlite', 'sqlite_path' => ':memory:']],
        ]));
    }

    public function testMemoryDriverIsRefusedInProductionAndPostgresIsRefusedExplicitly(): void
    {
        try {
            RateLimitStoreFactory::create(new ConfigRepository([
                'app' => ['env' => 'production'],
                'api' => ['rate_limit' => ['driver' => 'memory', 'table_prefix' => 'gtr_']],
            ]));
            self::fail('Deveria recusar driver memory em produção.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('local/testing', $exception->getMessage());
        }

        try {
            RateLimitStoreFactory::create(new ConfigRepository([
                'app' => ['env' => 'production'],
                'api' => ['rate_limit' => ['driver' => 'pgsql', 'table_prefix' => 'gtr_']],
            ]));
            self::fail('Deveria recusar driver pgsql.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('PostgreSQL', $exception->getMessage());
        }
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
