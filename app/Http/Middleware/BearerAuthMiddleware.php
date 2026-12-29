<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\ApiAuthorizationGuard;
use App\Http\Security\TokenAuthenticatorInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Exige Authorization: Bearer válido (fail-closed), rejeita spoofing de tenant
 * por cabeçalho e verifica escopo/fronteira via gouveatech/authorization.
 */
final class BearerAuthMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE_CLIENT = 'auth.client';

    public function __construct(
        private readonly TokenAuthenticatorInterface $tokens,
        private readonly Psr17Factory $factory,
        private readonly ?string $requiredScope = null,
        private readonly ApiAuthorizationGuard $authorization = new ApiAuthorizationGuard(),
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = trim($request->getHeaderLine('Authorization'));
        if (!str_starts_with(strtolower($header), 'bearer ')) {
            return $this->jsonError(401, 'unauthorized', 'Token Bearer ausente ou inválido.');
        }

        $plainToken = trim(substr($header, 7));

        try {
            $client = $this->tokens->authenticate($plainToken);
        } catch (Throwable) {
            return $this->jsonError(503, 'auth_unavailable', 'Serviço de autenticação temporariamente indisponível.');
        }

        if ($client === null) {
            return $this->jsonError(401, 'unauthorized', 'Token Bearer inválido, expirado ou revogado.');
        }

        // Nunca confia em cabeçalho arbitrário para definir tenant; divergência resulta em 403.
        foreach (['X-Tenant-Id', 'X-Tenant'] as $tenantHeader) {
            if ($request->hasHeader($tenantHeader)) {
                $claimed = trim($request->getHeaderLine($tenantHeader));
                if (!$this->authorization->assertTenantMatches($client, $claimed)) {
                    return $this->jsonError(403, 'tenant_mismatch', 'Acesso negado para o tenant informado.');
                }
            }
        }

        if ($this->requiredScope !== null) {
            $resourceId = $request->getUri()->getPath();
            if ($resourceId === '') {
                $resourceId = '/';
            }
            $decision = $this->authorization->authorize(
                client: $client,
                permission: $this->requiredScope,
                resourceTenant: $client->tenant,
                resourceType: 'api.endpoint',
                resourceId: $resourceId,
            );
            if ($decision->isUnavailable()) {
                return $this->jsonError(503, 'authorization_unavailable', 'Serviço de autorização temporariamente indisponível.');
            }
            if (!$decision->isGranted()) {
                return $this->jsonError(403, 'forbidden', 'Escopo insuficiente para acessar este endpoint.');
            }
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE_CLIENT, $client));
    }

    private function jsonError(int $status, string $code, string $message): ResponseInterface
    {
        $payload = (string) json_encode([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $response = $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->factory->createStream($payload));

        if ($status === 401) {
            $response = $response->withHeader('WWW-Authenticate', 'Bearer');
        }

        return $response;
    }
}
