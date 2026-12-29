<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\TokenStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Exige Authorization: Bearer válido (fail-closed) e verifica escopo opcional. */
final class BearerAuthMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE_CLIENT = 'auth.client';

    public function __construct(
        private readonly TokenStore $tokens,
        private readonly Psr17Factory $factory,
        private readonly ?string $requiredScope = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = trim($request->getHeaderLine('Authorization'));
        if (!str_starts_with(strtolower($header), 'bearer ')) {
            return $this->jsonError(401, 'unauthorized', 'Token Bearer ausente ou inválido.');
        }

        $plainToken = trim(substr($header, 7));
        $client = $this->tokens->authenticate($plainToken);
        if ($client === null) {
            return $this->jsonError(401, 'unauthorized', 'Token Bearer inválido.');
        }

        if ($this->requiredScope !== null && !$client->hasScope($this->requiredScope)) {
            return $this->jsonError(403, 'forbidden', 'Escopo insuficiente para acessar este endpoint.');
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
