<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Fábrica de conexões PDO dedicadas para SQLite e MySQL.
 *
 * Cada componente transacional (como PdoRateLimitStore) recebe sua própria conexão
 * para evitar conflito com transações abertas pela aplicação.
 * PostgreSQL não é suportado pelo PdoRateLimitStore publicado nesta versão.
 */
final class PdoConnectionFactory
{
    /**
     * @param array<string, mixed> $mysqlConfig
     */
    public static function create(
        string $driver,
        string $sqlitePath = '',
        array $mysqlConfig = [],
    ): PDO {
        $normalized = strtolower(trim($driver));

        return match ($normalized) {
            'sqlite' => self::sqlite($sqlitePath),
            'mysql' => self::mysql($mysqlConfig),
            'pgsql', 'postgresql' => throw new InvalidArgumentException(
                'PostgreSQL não é suportado pelo PdoRateLimitStore publicado em gouveatech/rate-limiter; utilize sqlite, mysql, file ou redis.',
            ),
            default => throw new InvalidArgumentException(
                sprintf('Driver PDO não suportado: %s.', $normalized === '' ? '(vazio)' : $normalized),
            ),
        };
    }

    public static function sqlite(string $path): PDO
    {
        $target = trim($path);
        if ($target === '') {
            throw new InvalidArgumentException('Caminho SQLite obrigatório.');
        }

        if ($target !== ':memory:') {
            $directory = dirname($target);
            if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
                throw new RuntimeException('Não foi possível criar o diretório do banco SQLite.');
            }
        }

        $pdo = new PDO('sqlite:' . $target, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('PRAGMA busy_timeout = 5000');
        if ($target !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL');
        }

        return $pdo;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function mysql(array $config): PDO
    {
        $host = is_string($config['host'] ?? null) ? trim($config['host']) : '';
        $port = is_int($config['port'] ?? null) ? $config['port'] : 3306;
        $database = is_string($config['database'] ?? null) ? trim($config['database']) : '';
        $username = is_string($config['username'] ?? null) ? $config['username'] : '';
        $password = is_string($config['password'] ?? null) ? $config['password'] : '';
        $charset = is_string($config['charset'] ?? null) && trim($config['charset']) !== ''
            ? trim($config['charset'])
            : 'utf8mb4';

        if ($host === '' || $database === '') {
            throw new InvalidArgumentException('Configuração MySQL incompleta (host e database são obrigatórios).');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
