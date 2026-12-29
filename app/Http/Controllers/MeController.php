<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BearerAuthMiddleware;
use App\Http\Security\AuthenticatedClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class MeController
{
    public function __construct(
        private readonly Psr17Factory $factory,
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $client = $request->getAttribute(BearerAuthMiddleware::ATTRIBUTE_CLIENT);
        if (!$client instanceof AuthenticatedClient) {
            return JsonResponder::json($this->factory, [
                'error' => [
                    'code' => 'unauthorized',
                    'message' => 'Contexto autenticado ausente.',
                ],
            ], 401);
        }

        return JsonResponder::json($this->factory, [
            'principal' => $client->principal,
            'tenantId' => $client->tenantId,
            'scopes' => $client->scopes,
        ]);
    }
}
