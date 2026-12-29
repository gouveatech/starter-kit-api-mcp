<?php

declare(strict_types=1);

namespace App\Console;

use App\Bootstrap\Settings;
use App\Http\Security\PdoTokenRepository;
use App\Infrastructure\Database\PdoConnectionFactory;
use App\Infrastructure\RateLimit\RateLimitStoreFactory;
use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Environment\Environment;
use InvalidArgumentException;
use Throwable;

/**
 * CLI administrativa privilegiada para setup de schema, ciclo de vida de tokens
 * e manutenção (prune) de rate limit. Nenhum endpoint HTTP expõe estas operações.
 */
final class AdminCli
{
    /**
     * @param list<string> $argv
     * @param resource $stdout
     * @param resource $stderr
     */
    public function run(
        string $root,
        Environment $environment,
        array $argv,
        $stdout,
        $stderr,
    ): int {
        $command = $argv[1] ?? '';
        $options = $this->parseOptions(array_slice($argv, 2));

        try {
            $config = Settings::load($root, $environment);

            return match ($command) {
                'setup' => $this->handleSetup($config, $stdout),
                'token:issue' => $this->handleTokenIssue($config, $options, $stdout),
                'token:revoke' => $this->handleTokenRevoke($config, $options, $stdout),
                'token:rotate' => $this->handleTokenRotate($config, $options, $stdout),
                'token:list' => $this->handleTokenList($config, $options, $stdout),
                'rate-limit:prune' => $this->handleRateLimitPrune($config, $options, $stdout),
                default => $this->fail($stderr, 'Comandos disponíveis: setup, token:issue, token:revoke, token:rotate, token:list, rate-limit:prune.'),
            };
        } catch (InvalidArgumentException $exception) {
            return $this->fail($stderr, $exception->getMessage());
        } catch (Throwable) {
            return $this->fail($stderr, 'Não foi possível concluir a operação administrativa.');
        }
    }

    /**
     * @param resource $stdout
     */
    private function handleSetup(ConfigRepository $config, $stdout): int
    {
        $rateStore = RateLimitStoreFactory::create($config);
        RateLimitStoreFactory::createSchema($rateStore);

        $tokenRepo = $this->createTokenRepository($config);
        $tokenRepo->createSchema();

        return $this->writeJson($stdout, [
            'ok' => true,
            'rateLimitDriver' => $config->string('api.rate_limit.driver') ?? 'sqlite',
            'tokensDriver' => $config->string('api.tokens.driver') ?? 'sqlite',
        ]);
    }

    /**
     * @param array<string, string> $options
     * @param resource $stdout
     */
    private function handleTokenIssue(ConfigRepository $config, array $options, $stdout): int
    {
        $principal = $this->requireOption($options, 'principal');
        $tenantId = $this->requireOption($options, 'tenant');
        $scopesRaw = $this->requireOption($options, 'scopes');
        $scopes = array_values(array_filter(array_map('trim', explode(',', $scopesRaw)), static fn (string $s): bool => $s !== ''));
        $expiresAt = $this->parseExpiry($options['expires'] ?? null);
        $note = isset($options['note']) ? trim($options['note']) : '';
        $metadata = $note !== '' ? ['note' => $note] : [];

        $repo = $this->createTokenRepository($config);
        $issued = $repo->issue($principal, $tenantId, $scopes, $expiresAt, $metadata);

        return $this->writeJson($stdout, [
            'ok' => true,
            'token' => $issued->record->toPublicArray(),
            'plainTextToken' => $issued->plainTextToken,
            'warning' => 'Exibido uma única vez. Armazene em local seguro.',
        ]);
    }

    /**
     * @param array<string, string> $options
     * @param resource $stdout
     */
    private function handleTokenRevoke(ConfigRepository $config, array $options, $stdout): int
    {
        $id = $this->requireOption($options, 'id');
        $repo = $this->createTokenRepository($config);
        $revoked = $repo->revoke($id);

        return $this->writeJson($stdout, [
            'ok' => true,
            'id' => $id,
            'revoked' => $revoked,
        ]);
    }

    /**
     * @param array<string, string> $options
     * @param resource $stdout
     */
    private function handleTokenRotate(ConfigRepository $config, array $options, $stdout): int
    {
        $id = $this->requireOption($options, 'id');
        $expiresAt = $this->parseExpiry($options['expires'] ?? null);
        $repo = $this->createTokenRepository($config);
        $issued = $repo->rotate($id, $expiresAt);

        return $this->writeJson($stdout, [
            'ok' => true,
            'rotatedFrom' => $id,
            'token' => $issued->record->toPublicArray(),
            'plainTextToken' => $issued->plainTextToken,
            'warning' => 'Token anterior revogado. Exibido uma única vez.',
        ]);
    }

    /**
     * @param array<string, string> $options
     * @param resource $stdout
     */
    private function handleTokenList(ConfigRepository $config, array $options, $stdout): int
    {
        $tenantId = isset($options['tenant']) ? trim($options['tenant']) : null;
        $repo = $this->createTokenRepository($config);
        $records = array_map(
            static fn ($record): array => $record->toPublicArray(),
            $repo->listMetadata($tenantId !== '' ? $tenantId : null),
        );

        return $this->writeJson($stdout, [
            'ok' => true,
            'count' => count($records),
            'tokens' => $records,
        ]);
    }

    /**
     * @param array<string, string> $options
     * @param resource $stdout
     */
    private function handleRateLimitPrune(ConfigRepository $config, array $options, $stdout): int
    {
        $limit = isset($options['limit']) ? (int) $options['limit'] : 1_000;
        if ($limit < 1 || $limit > 100_000) {
            throw new InvalidArgumentException('Parâmetro --limit deve estar entre 1 e 100000.');
        }

        $store = RateLimitStoreFactory::create($config);
        $removed = RateLimitStoreFactory::prune($store, $limit);

        return $this->writeJson($stdout, [
            'ok' => true,
            'removed' => $removed,
        ]);
    }

    private function createTokenRepository(ConfigRepository $config): PdoTokenRepository
    {
        $driver = strtolower(trim($config->string('api.tokens.driver') ?? 'sqlite'));
        $sqlitePath = $config->string('api.tokens.sqlite_path') ?? '';
        /** @var array<string, mixed> $mysqlConfig */
        $mysqlConfig = is_array($config->get('api.tokens.mysql')) ? $config->get('api.tokens.mysql') : [];
        $prefix = $config->string('api.tokens.table_prefix') ?? 'gta_';

        $pdo = PdoConnectionFactory::create($driver, $sqlitePath, $mysqlConfig);

        return new PdoTokenRepository($pdo, $prefix);
    }

    /**
     * @param list<string> $args
     * @return array<string, string>
     */
    private function parseOptions(array $args): array
    {
        $options = [];
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--')) {
                continue;
            }
            $pair = substr($arg, 2);
            $eq = strpos($pair, '=');
            if ($eq === false) {
                $options[trim($pair)] = '1';
                continue;
            }
            $key = trim(substr($pair, 0, $eq));
            $value = substr($pair, $eq + 1);
            if ($key !== '') {
                $options[$key] = $value;
            }
        }

        return $options;
    }

    /**
     * @param array<string, string> $options
     */
    private function requireOption(array $options, string $name): string
    {
        $value = trim($options[$name] ?? '');
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('Parâmetro obrigatório ausente: --%s=...', $name));
        }

        return $value;
    }

    private function parseExpiry(?string $raw): ?DateTimeImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return (new DateTimeImmutable(trim($raw), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @param resource $stdout
     * @param array<string, mixed> $payload
     */
    private function writeJson($stdout, array $payload): int
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        fwrite($stdout, $json . PHP_EOL);

        return 0;
    }

    /**
     * @param resource $stderr
     */
    private function fail($stderr, string $message): int
    {
        fwrite($stderr, 'Erro: ' . $message . PHP_EOL);

        return 1;
    }
}
