<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BearerAuthMiddleware;
use App\Http\Security\ApiAuthorizationGuard;
use App\Http\Security\AuthenticatedClient;
use GouveaTech\Validator\Validator;
use JsonException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Exemplo de validação JSON com gouveatech/validator e isolamento de tenant autenticado. */
final class ItemValidationController
{
    public function __construct(
        private readonly Psr17Factory $factory,
        private readonly ApiAuthorizationGuard $authorization = new ApiAuthorizationGuard(),
    ) {
    }

    public function store(ServerRequestInterface $request): ResponseInterface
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

        $rawBody = (string) $request->getBody();
        if (trim($rawBody) === '') {
            return JsonResponder::json($this->factory, [
                'error' => [
                    'code' => 'bad_request',
                    'message' => 'Corpo JSON obrigatório.',
                ],
            ], 400);
        }

        try {
            $decoded = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return JsonResponder::json($this->factory, [
                'error' => [
                    'code' => 'bad_request',
                    'message' => 'JSON inválido.',
                ],
            ], 400);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return JsonResponder::json($this->factory, [
                'error' => [
                    'code' => 'bad_request',
                    'message' => 'O payload deve ser um objeto JSON.',
                ],
            ], 400);
        }

        // Impede que o payload declare acesso para outro tenant além do token autenticado.
        foreach (['tenantId', 'tenant_id'] as $tenantField) {
            if (array_key_exists($tenantField, $decoded)) {
                $claimed = is_string($decoded[$tenantField]) ? $decoded[$tenantField] : '';
                if (!$this->authorization->assertTenantMatches($client, $claimed)) {
                    return JsonResponder::json($this->factory, [
                        'error' => [
                            'code' => 'tenant_mismatch',
                            'message' => 'Acesso negado para o tenant informado.',
                        ],
                    ], 403);
                }
            }
        }

        $validation = Validator::make(
            data: $decoded,
            rules: [
                'name' => 'required|string|min:2|max:120',
                'email' => 'required|email',
                'quantity' => 'required|integer|min:1|max:1000',
            ],
        )->validate();

        if ($validation->fails()) {
            return JsonResponder::json($this->factory, [
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Dados inválidos.',
                    'fields' => $validation->messages(),
                ],
            ], 422);
        }

        return JsonResponder::json($this->factory, [
            'valid' => true,
            'tenantId' => $client->tenantId,
            'item' => [
                'name' => $decoded['name'],
                'email' => $decoded['email'],
                'quantity' => $decoded['quantity'],
            ],
        ]);
    }
}
