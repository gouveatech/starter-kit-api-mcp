<?php

declare(strict_types=1);

namespace App\Http\Security;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GouveaTech\Authorization\Permission\PermissionName;
use GouveaTech\Multitenant\TenantId;
use InvalidArgumentException;
use JsonException;
use PDO;
use RuntimeException;
use SensitiveParameter;

/**
 * Repositório persistente de tokens Bearer via PDO (SQLite ou MySQL).
 *
 * Nunca armazena tokens em texto puro: apenas o hash SHA-256 é persistido.
 * A criação de schema é separada da autenticação (execute createSchema() via CLI administrativa).
 */
final class PdoTokenRepository implements TokenAuthenticatorInterface
{
    private readonly string $driver;
    private readonly string $table;

    public function __construct(
        private readonly PDO $pdo,
        string $tablePrefix = 'gta_',
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,19}\z/D', $tablePrefix) !== 1) {
            throw new InvalidArgumentException('Prefixo da tabela de tokens inválido.');
        }

        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, ['sqlite', 'mysql'], true)) {
            throw new InvalidArgumentException('Repositório de tokens PDO suporta apenas SQLite e MySQL.');
        }

        $this->driver = $driver;
        $this->table = $tablePrefix . 'api_tokens';
    }

    public function createSchema(): void
    {
        if ($this->driver === 'mysql') {
            $sql = 'CREATE TABLE IF NOT EXISTS ' . $this->table . ' ('
                . 'id VARCHAR(64) NOT NULL PRIMARY KEY, '
                . 'token_hash CHAR(64) NOT NULL UNIQUE, '
                . 'principal VARCHAR(191) NOT NULL, '
                . 'tenant_id VARCHAR(128) NOT NULL, '
                . 'scopes_json TEXT NOT NULL, '
                . 'created_at VARCHAR(40) NOT NULL, '
                . 'expires_at VARCHAR(40) NULL, '
                . 'revoked_at VARCHAR(40) NULL, '
                . 'metadata_json TEXT NOT NULL, '
                . 'INDEX ' . $this->table . '_tenant_idx (tenant_id)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            $this->pdo->exec($sql);

            return;
        }

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . $this->table . ' ('
            . 'id TEXT NOT NULL PRIMARY KEY, '
            . 'token_hash TEXT NOT NULL UNIQUE, '
            . 'principal TEXT NOT NULL, '
            . 'tenant_id TEXT NOT NULL, '
            . 'scopes_json TEXT NOT NULL, '
            . 'created_at TEXT NOT NULL, '
            . 'expires_at TEXT NULL, '
            . 'revoked_at TEXT NULL, '
            . 'metadata_json TEXT NOT NULL'
            . ')',
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS ' . $this->table . '_tenant_idx ON ' . $this->table . ' (tenant_id)',
        );
    }

    /**
     * @param list<string> $scopes
     * @param array<string, scalar|null> $metadata
     */
    public function issue(
        string $principal,
        string $tenantId,
        array $scopes,
        ?DateTimeImmutable $expiresAt = null,
        array $metadata = [],
        ?DateTimeImmutable $now = null,
    ): IssuedToken {
        $principal = trim($principal);
        if ($principal === '' || strlen($principal) > 191 || preg_match('/[\x00-\x1f\x7f]/', $principal) === 1) {
            throw new InvalidArgumentException('Principal inválido.');
        }

        $validatedTenant = TenantId::fromText(trim($tenantId));
        $normalizedScopes = $this->validateScopes($scopes);
        $createdAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $normalizedExpiry = $expiresAt?->setTimezone(new DateTimeZone('UTC'));
        if ($normalizedExpiry !== null && $normalizedExpiry <= $createdAt) {
            throw new InvalidArgumentException('A data de expiração deve ser futura.');
        }

        $safeMetadata = $this->sanitizeMetadata($metadata);
        $id = 'tok_' . bin2hex(random_bytes(12));
        $plain = 'gtapi_' . bin2hex(random_bytes(32));
        $hash = hash('sha256', $plain);

        $record = new ApiTokenRecord(
            id: $id,
            tokenHash: $hash,
            principal: $principal,
            tenantId: $validatedTenant->value(),
            scopes: $normalizedScopes,
            createdAt: $createdAt,
            expiresAt: $normalizedExpiry,
            revokedAt: null,
            metadata: $safeMetadata,
        );

        $this->insertRecord($record);

        return new IssuedToken($record, $plain);
    }

    public function authenticate(
        #[SensitiveParameter] string $plainToken,
        ?DateTimeImmutable $now = null,
    ): ?AuthenticatedClient {
        $trimmed = trim($plainToken);
        if ($trimmed === '') {
            return null;
        }

        $candidateHash = hash('sha256', $trimmed);
        $statement = $this->pdo->prepare(
            'SELECT id, token_hash, principal, tenant_id, scopes_json, created_at, expires_at, revoked_at, metadata_json '
            . 'FROM ' . $this->table . ' WHERE token_hash = :hash LIMIT 1',
        );
        $statement->execute(['hash' => $candidateHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $record = $this->hydrateRow($row);
        if (!hash_equals($record->tokenHash, $candidateHash)) {
            return null;
        }

        $instant = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        if ($record->isRevoked() || $record->isExpiredAt($instant)) {
            return null;
        }

        return new AuthenticatedClient(
            principal: $record->principal,
            tenant: TenantId::fromText($record->tenantId),
            scopes: $record->scopes,
            tokenId: $record->id,
        );
    }

    public function findById(string $tokenId): ?ApiTokenRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, token_hash, principal, tenant_id, scopes_json, created_at, expires_at, revoked_at, metadata_json '
            . 'FROM ' . $this->table . ' WHERE id = :id LIMIT 1',
        );
        $statement->execute(['id' => trim($tokenId)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    public function revoke(string $tokenId, ?DateTimeImmutable $now = null): bool
    {
        $revokedAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(DateTimeInterface::ATOM);

        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->table . ' SET revoked_at = :revoked_at WHERE id = :id AND revoked_at IS NULL',
        );
        $statement->execute([
            'revoked_at' => $revokedAt,
            'id' => trim($tokenId),
        ]);

        return $statement->rowCount() > 0;
    }

    public function rotate(
        string $tokenId,
        ?DateTimeImmutable $newExpiresAt = null,
        ?DateTimeImmutable $now = null,
    ): IssuedToken {
        $instant = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $this->beginRotationTransaction();

        try {
            $existing = $this->findById($tokenId);
            if ($existing === null) {
                throw new RuntimeException('Token não encontrado para rotação.');
            }
            if ($existing->isRevoked()) {
                throw new RuntimeException('Não é possível rotacionar um token já revogado.');
            }

            if (!$this->revoke($existing->id, $instant)) {
                throw new RuntimeException('Falha ao revogar o token anterior durante a rotação.');
            }

            $metadata = $existing->metadata;
            $metadata['rotatedFrom'] = $existing->id;
            $issued = $this->issue(
                principal: $existing->principal,
                tenantId: $existing->tenantId,
                scopes: $existing->scopes,
                expiresAt: $newExpiresAt ?? $existing->expiresAt,
                metadata: $metadata,
                now: $instant,
            );

            if (!$this->pdo->commit()) {
                throw new RuntimeException('Não foi possível confirmar a rotação do token.');
            }

            return $issued;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function beginRotationTransaction(): void
    {
        if ($this->pdo->inTransaction() || !$this->pdo->beginTransaction()) {
            throw new RuntimeException('A rotação de token exige uma transação PDO dedicada.');
        }
    }

    /**
     * @return list<ApiTokenRecord>
     */
    public function listMetadata(?string $tenantId = null): array
    {
        if ($tenantId !== null && trim($tenantId) !== '') {
            $statement = $this->pdo->prepare(
                'SELECT id, token_hash, principal, tenant_id, scopes_json, created_at, expires_at, revoked_at, metadata_json '
                . 'FROM ' . $this->table . ' WHERE tenant_id = :tenant_id ORDER BY created_at DESC',
            );
            $statement->execute(['tenant_id' => trim($tenantId)]);
        } else {
            $statement = $this->pdo->query(
                'SELECT id, token_hash, principal, tenant_id, scopes_json, created_at, expires_at, revoked_at, metadata_json '
                . 'FROM ' . $this->table . ' ORDER BY created_at DESC',
            );
            if ($statement === false) {
                throw new RuntimeException('Não foi possível consultar tokens.');
            }
        }

        $records = [];
        while (is_array($row = $statement->fetch(PDO::FETCH_ASSOC))) {
            $records[] = $this->hydrateRow($row);
        }

        return $records;
    }

    private function insertRecord(ApiTokenRecord $record): void
    {
        try {
            $scopesJson = json_encode($record->scopes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $metadataJson = json_encode($record->metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new RuntimeException('Não foi possível serializar os metadados do token.', 0, $exception);
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->table
            . ' (id, token_hash, principal, tenant_id, scopes_json, created_at, expires_at, revoked_at, metadata_json) '
            . 'VALUES (:id, :token_hash, :principal, :tenant_id, :scopes_json, :created_at, :expires_at, :revoked_at, :metadata_json)',
        );
        $statement->execute([
            'id' => $record->id,
            'token_hash' => $record->tokenHash,
            'principal' => $record->principal,
            'tenant_id' => $record->tenantId,
            'scopes_json' => $scopesJson,
            'created_at' => $record->createdAt->format(DateTimeInterface::ATOM),
            'expires_at' => $record->expiresAt?->format(DateTimeInterface::ATOM),
            'revoked_at' => $record->revokedAt?->format(DateTimeInterface::ATOM),
            'metadata_json' => $metadataJson,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): ApiTokenRecord
    {
        $id = is_string($row['id'] ?? null) ? $row['id'] : '';
        $hash = is_string($row['token_hash'] ?? null) ? $row['token_hash'] : '';
        $principal = is_string($row['principal'] ?? null) ? $row['principal'] : '';
        $tenantId = is_string($row['tenant_id'] ?? null) ? $row['tenant_id'] : '';
        $scopesRaw = is_string($row['scopes_json'] ?? null) ? $row['scopes_json'] : '[]';
        $createdAtRaw = is_string($row['created_at'] ?? null) ? $row['created_at'] : '';
        $expiresAtRaw = is_string($row['expires_at'] ?? null) ? $row['expires_at'] : null;
        $revokedAtRaw = is_string($row['revoked_at'] ?? null) ? $row['revoked_at'] : null;
        $metadataRaw = is_string($row['metadata_json'] ?? null) ? $row['metadata_json'] : '{}';

        $decodedScopes = json_decode($scopesRaw, true);
        $scopes = [];
        if (is_array($decodedScopes)) {
            foreach ($decodedScopes as $scope) {
                if (is_string($scope) && $scope !== '') {
                    $scopes[] = $scope;
                }
            }
        }

        $decodedMeta = json_decode($metadataRaw, true);
        /** @var array<string, scalar|null> $metadata */
        $metadata = [];
        if (is_array($decodedMeta)) {
            foreach ($decodedMeta as $key => $value) {
                if (is_string($key) && (is_scalar($value) || $value === null)) {
                    $metadata[$key] = $value;
                }
            }
        }

        return new ApiTokenRecord(
            id: $id,
            tokenHash: $hash,
            principal: $principal,
            tenantId: $tenantId,
            scopes: $scopes,
            createdAt: new DateTimeImmutable($createdAtRaw),
            expiresAt: $expiresAtRaw !== null && $expiresAtRaw !== '' ? new DateTimeImmutable($expiresAtRaw) : null,
            revokedAt: $revokedAtRaw !== null && $revokedAtRaw !== '' ? new DateTimeImmutable($revokedAtRaw) : null,
            metadata: $metadata,
        );
    }

    /**
     * @param list<string> $scopes
     * @return list<string>
     */
    private function validateScopes(array $scopes): array
    {
        $normalized = [];
        foreach ($scopes as $scope) {
            $trimmed = trim($scope);
            if ($trimmed === '') {
                continue;
            }
            // Reutiliza validação de PermissionName (rejeita wildcards como "*").
            $permission = new PermissionName($trimmed);
            if (!in_array($permission->value, $normalized, true)) {
                $normalized[] = $permission->value;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('Informe ao menos um escopo válido.');
        }

        return $normalized;
    }

    /**
     * @param array<string, scalar|null> $metadata
     * @return array<string, scalar|null>
     */
    private function sanitizeMetadata(array $metadata): array
    {
        $sanitized = [];
        foreach ($metadata as $key => $value) {
            if (in_array(strtolower($key), ['token', 'secret', 'password', 'plaintexttoken', 'tokenhash'], true)) {
                continue;
            }
            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
