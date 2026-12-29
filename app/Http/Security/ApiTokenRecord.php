<?php

declare(strict_types=1);

namespace App\Http\Security;

use DateTimeImmutable;
use DateTimeInterface;
use SensitiveParameter;

/**
 * Representa os metadados persistidos de um token de API.
 * O hash nunca é exposto em toPublicArray() ou em var_dump/debugInfo.
 */
final class ApiTokenRecord
{
    /**
     * @param list<string> $scopes
     * @param array<string, scalar|null> $metadata
     */
    public function __construct(
        public readonly string $id,
        #[SensitiveParameter] public readonly string $tokenHash,
        public readonly string $principal,
        public readonly string $tenantId,
        public readonly array $scopes,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $expiresAt = null,
        public readonly ?DateTimeImmutable $revokedAt = null,
        public readonly array $metadata = [],
    ) {
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'principal' => $this->principal,
            'tenantId' => $this->tenantId,
            'scopes' => $this->scopes,
            'createdAt' => $this->createdAt->format(DateTimeInterface::ATOM),
            'expiresAt' => $this->expiresAt?->format(DateTimeInterface::ATOM),
            'revokedAt' => $this->revokedAt?->format(DateTimeInterface::ATOM),
            'metadata' => $this->metadata,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $info = $this->toPublicArray();
        $info['tokenHash'] = '[REDACTED]';

        return $info;
    }
}
