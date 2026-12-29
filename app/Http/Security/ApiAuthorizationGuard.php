<?php

declare(strict_types=1);

namespace App\Http\Security;

use GouveaTech\Authorization\Authorization\AuthorizationManager;
use GouveaTech\Authorization\Authorization\AuthorizationTenantMode;
use GouveaTech\Authorization\Context\AuthorizationContext;
use GouveaTech\Authorization\Context\TenantReference;
use GouveaTech\Authorization\Contract\PermissionAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\TenantMembershipProviderInterface;
use GouveaTech\Authorization\Decision\AuthorizationDecision;
use GouveaTech\Authorization\Decision\AuthorizationVote;
use GouveaTech\Authorization\Identity\AuthorizationPrincipal;
use GouveaTech\Authorization\Permission\PermissionName;
use GouveaTech\Authorization\Provider\DenyAllRoleAssignmentProvider;
use GouveaTech\Authorization\Request\AuthorizationRequest;
use GouveaTech\Authorization\Request\AuthorizationResource;
use GouveaTech\Authorization\Request\AuthorizationResourceScope;
use GouveaTech\Authorization\Role\RoleName;
use GouveaTech\Multitenant\TenantAccessGuard;
use GouveaTech\Multitenant\TenantId;
use Throwable;

/**
 * Integra gouveatech/authorization (STRICT_MULTITENANT) e gouveatech/multitenant (TenantAccessGuard)
 * sobre o cliente resolvido pelo autenticador de tokens.
 */
final class ApiAuthorizationGuard
{
    private readonly TenantAccessGuard $tenantGuard;

    public function __construct(?TenantAccessGuard $tenantGuard = null)
    {
        $this->tenantGuard = $tenantGuard ?? new TenantAccessGuard();
    }

    public function assertTenantMatches(AuthenticatedClient $client, string $claimedTenantId): bool
    {
        $trimmed = trim($claimedTenantId);
        if ($trimmed === '') {
            return false;
        }

        try {
            $claimed = TenantId::fromText($trimmed);
            $this->tenantGuard->assertBelongsToTenant($client->tenantContext, $claimed);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function authorize(
        AuthenticatedClient $client,
        string $permission,
        ?TenantId $resourceTenant = null,
        string $resourceType = 'api.endpoint',
        string $resourceId = 'default',
    ): AuthorizationDecision {
        try {
            $permissionName = new PermissionName($permission);
        } catch (Throwable) {
            return AuthorizationDecision::denied('invalid_permission');
        }

        $actorTenantRef = TenantReference::fromMultitenantId($client->tenant);
        $targetTenant = $resourceTenant ?? $client->tenant;
        $targetTenantRef = TenantReference::fromMultitenantId($targetTenant);

        $principal = new AuthorizationPrincipal(
            subject: 'api_token',
            identifier: $client->principal,
            context: $client->tenantId,
            version: $client->tokenId,
        );

        $membershipProvider = new class ($client->principal, $actorTenantRef) implements TenantMembershipProviderInterface {
            public function __construct(
                private readonly string $expectedPrincipal,
                private readonly TenantReference $expectedTenant,
            ) {
            }

            public function belongsTo(AuthorizationPrincipal $principal, TenantReference $tenant): bool
            {
                return $principal->subject === 'api_token'
                    && hash_equals($this->expectedPrincipal, $principal->identifier)
                    && $this->expectedTenant->equals($tenant);
            }
        };

        $permissionProvider = new class ($client->scopes) implements PermissionAssignmentProviderInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(private readonly array $scopes)
            {
            }

            public function directVotesFor(
                AuthorizationPrincipal $principal,
                PermissionName $permission,
                AuthorizationContext $context,
            ): iterable {
                return in_array($permission->value, $this->scopes, true)
                    ? [AuthorizationVote::GRANT]
                    : [];
            }

            public function roleVotesFor(
                RoleName $role,
                AuthorizationPrincipal $principal,
                PermissionName $permission,
                AuthorizationContext $context,
            ): iterable {
                return [];
            }
        };

        $manager = new AuthorizationManager(
            roleAssignments: new DenyAllRoleAssignmentProvider(),
            permissionAssignments: $permissionProvider,
            tenantMode: AuthorizationTenantMode::STRICT_MULTITENANT,
            tenantMembershipProvider: $membershipProvider,
        );

        $context = new AuthorizationContext(
            tenant: $actorTenantRef,
            correlationId: null,
            attributes: ['token_id' => $client->tokenId],
        );

        $resource = new AuthorizationResource(
            type: $resourceType,
            identifier: $resourceId,
            owner: null,
            tenant: $targetTenantRef,
            subject: null,
            scope: AuthorizationResourceScope::TENANT_SCOPED,
        );

        return $manager->decide(new AuthorizationRequest(
            principal: $principal,
            permission: $permissionName,
            context: $context,
            resource: $resource,
        ));
    }
}
