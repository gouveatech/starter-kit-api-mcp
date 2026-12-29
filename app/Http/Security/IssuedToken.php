<?php

declare(strict_types=1);

namespace App\Http\Security;

use SensitiveParameter;

/**
 * Retorno exclusivo de emissão/rotação: contém o token em texto puro uma única vez.
 */
final class IssuedToken
{
    public function __construct(
        public readonly ApiTokenRecord $record,
        #[SensitiveParameter] public readonly string $plainTextToken,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'record' => $this->record->toPublicArray(),
            'plainTextToken' => '[REDACTED]',
        ];
    }
}
