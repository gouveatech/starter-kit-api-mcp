<?php

declare(strict_types=1);

namespace App\Infrastructure\RateLimit;

use App\Infrastructure\Database\PdoConnectionFactory;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\RateLimiter\Store\FileRateLimitStore;
use GouveaTech\RateLimiter\Store\InMemoryRateLimitStore;
use GouveaTech\RateLimiter\Store\PdoRateLimitStore;
use GouveaTech\RateLimiter\Store\RateLimitStoreInterface;
use GouveaTech\RateLimiter\Store\RedisRateLimitStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Resolve o backend persistente de rate limiting reutilizando gouveatech/rate-limiter.
 *
 * Não há fallback silencioso para memória em produção.
 */
final class RateLimitStoreFactory
{
    public static function create(ConfigRepository $config, bool $requireInitialized = false): RateLimitStoreInterface
    {
        $driver = strtolower(trim($config->string('api.rate_limit.driver') ?? 'sqlite'));
        $env = strtolower(trim($config->string('app.env') ?? 'production'));
        $prefix = $config->string('api.rate_limit.table_prefix') ?? 'gtr_';

        if ($driver === 'sqlite') {
            $path = trim($config->string('api.rate_limit.sqlite_path') ?? '');
            if ($path === ':memory:' || str_starts_with(strtolower($path), 'file:')) {
                throw new RuntimeException('O rate limit SQLite exige um caminho de arquivo persistente, sem URI.');
            }
            if ($requireInitialized && !is_file($path)) {
                throw new RuntimeException('Banco SQLite de rate limit não inicializado.');
            }
        }

        return match ($driver) {
            'sqlite' => self::createPdoStore('sqlite', $config, $prefix),
            'mysql' => self::createPdoStore('mysql', $config, $prefix),
            'file' => self::createFileStore($config),
            'redis' => self::createRedisStore($config),
            'memory' => self::createMemoryStore($env),
            'pgsql', 'postgresql' => throw new InvalidArgumentException(
                'PostgreSQL não é suportado pelo PdoRateLimitStore publicado em gouveatech/rate-limiter; utilize sqlite, mysql, file ou redis.',
            ),
            default => throw new InvalidArgumentException(
                sprintf('Driver de rate limit não suportado: %s.', $driver === '' ? '(vazio)' : $driver),
            ),
        };
    }

    public static function createSchema(RateLimitStoreInterface $store): void
    {
        if ($store instanceof PdoRateLimitStore) {
            $store->createSchema();
        }
    }

    public static function prune(RateLimitStoreInterface $store, int $limit = 1_000): int
    {
        if ($store instanceof PdoRateLimitStore || $store instanceof FileRateLimitStore) {
            return $store->prune($limit);
        }

        return 0;
    }

    private static function createPdoStore(string $driver, ConfigRepository $config, string $prefix): PdoRateLimitStore
    {
        $sqlitePath = $config->string('api.rate_limit.sqlite_path') ?? '';
        /** @var array<string, mixed> $mysqlConfig */
        $mysqlConfig = is_array($config->get('api.rate_limit.mysql')) ? $config->get('api.rate_limit.mysql') : [];

        // Conexão PDO dedicada exclusiva para o PdoRateLimitStore.
        $pdo = PdoConnectionFactory::create($driver, $sqlitePath, $mysqlConfig);

        return new PdoRateLimitStore($pdo, $prefix, initializeSchema: false);
    }

    private static function createFileStore(ConfigRepository $config): FileRateLimitStore
    {
        $dir = trim($config->string('api.rate_limit.file_dir') ?? '');
        if ($dir === '') {
            throw new InvalidArgumentException('Diretório obrigatório para driver file de rate limit.');
        }

        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Não foi possível criar o diretório de rate limit.');
        }

        return new FileRateLimitStore($dir);
    }

    private static function createRedisStore(ConfigRepository $config): RedisRateLimitStore
    {
        if (!class_exists('Redis')) {
            throw new RuntimeException('Extensão ext-redis não está disponível para o driver redis de rate limit.');
        }

        /** @var array<string, mixed> $redisConfig */
        $redisConfig = is_array($config->get('api.rate_limit.redis')) ? $config->get('api.rate_limit.redis') : [];
        $host = is_string($redisConfig['host'] ?? null) && trim($redisConfig['host']) !== ''
            ? trim($redisConfig['host'])
            : '127.0.0.1';
        $port = is_int($redisConfig['port'] ?? null) ? $redisConfig['port'] : 6379;
        $timeout = is_float($redisConfig['timeout'] ?? null) || is_int($redisConfig['timeout'] ?? null)
            ? (float) $redisConfig['timeout']
            : 1.5;
        $password = is_string($redisConfig['password'] ?? null) ? $redisConfig['password'] : '';
        $database = is_int($redisConfig['database'] ?? null) ? $redisConfig['database'] : 0;
        $prefix = is_string($redisConfig['prefix'] ?? null) && trim($redisConfig['prefix']) !== ''
            ? trim($redisConfig['prefix'])
            : 'gouveatech:rate-limit:v1:';
        $noEviction = ($redisConfig['no_eviction_guaranteed'] ?? false) === true;

        $redisClass = 'Redis';
        $client = new $redisClass();
        if (!$client->connect($host, $port, $timeout)) {
            throw new RuntimeException('Não foi possível conectar ao servidor Redis configurado.');
        }
        if ($password !== '' && !$client->auth($password)) {
            throw new RuntimeException('Falha na autenticação Redis do rate limit.');
        }
        if ($database < 0 || ($database > 0 && !$client->select($database))) {
            throw new RuntimeException('Banco Redis de rate limit inválido ou indisponível.');
        }

        return new RedisRateLimitStore($client, $prefix, 128, $noEviction);
    }

    private static function createMemoryStore(string $env): InMemoryRateLimitStore
    {
        if (!in_array($env, ['testing', 'local'], true)) {
            throw new RuntimeException(
                'InMemoryRateLimitStore não é permitido fora dos ambientes local/testing; configure sqlite, mysql, file ou redis.',
            );
        }

        return new InMemoryRateLimitStore();
    }
}
