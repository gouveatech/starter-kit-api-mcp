<?php

declare(strict_types=1);

namespace App\Http\Security;

/** Identidade autenticada resolvida a partir de um token Bearer. */
final class AuthenticatedClient
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public readonly string $principal,
        public readonly string $tenantId,
        public readonly array $scopes,
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return in_array('*', $this->scopes, true) || in_array($scope, $this->scopes, true);
    }
}
