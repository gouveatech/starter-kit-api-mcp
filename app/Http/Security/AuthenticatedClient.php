<?php

declare(strict_types=1);

namespace App\Http\Security;

use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;

/** Identidade autenticada resolvida a partir de um token Bearer. */
final class AuthenticatedClient
{
    public readonly string $tenantId;
    public readonly TenantContext $tenantContext;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public readonly string $principal,
        public readonly TenantId $tenant,
        public readonly array $scopes,
        public readonly string $tokenId = 'env',
    ) {
        $this->tenantId = $tenant->value();
        $this->tenantContext = new TenantContext(new Tenant($tenant, true));
    }

    /**
     * @param list<string> $scopes
     */
    public static function fromStringTenant(
        string $principal,
        string $tenantId,
        array $scopes,
        string $tokenId = 'env',
    ): self {
        /** @var list<string> $normalizedScopes */
        $normalizedScopes = array_values(array_filter(
            array_map(static fn (string $s): string => trim($s), $scopes),
            static fn (string $s): bool => $s !== '',
        ));

        return new self(
            principal: $principal,
            tenant: TenantId::fromText($tenantId),
            scopes: $normalizedScopes,
            tokenId: $tokenId,
        );
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
