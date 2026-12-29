<?php

declare(strict_types=1);

namespace App\Http;

/** Fonte única declarativa dos endpoints HTTP expostos pela API e pela ferramenta MCP. */
final class EndpointCatalog
{
    /**
     * @return list<array{method: string, path: string, auth: 'public'|'bearer', scope: string|null, description: string}>
     */
    public function all(): array
    {
        return [
            [
                'method' => 'GET',
                'path' => '/health',
                'auth' => 'public',
                'scope' => null,
                'description' => 'Verifica se a aplicação HTTP está ativa.',
            ],
            [
                'method' => 'GET',
                'path' => '/api/v1/status',
                'auth' => 'public',
                'scope' => null,
                'description' => 'Retorna metadados públicos não sensíveis do serviço.',
            ],
            [
                'method' => 'GET',
                'path' => '/api/v1/me',
                'auth' => 'bearer',
                'scope' => 'api:read',
                'description' => 'Retorna identidade, tenant e escopos do token Bearer autenticado.',
            ],
            [
                'method' => 'POST',
                'path' => '/api/v1/items/validate',
                'auth' => 'bearer',
                'scope' => 'items:write',
                'description' => 'Valida payload JSON de item usando gouveatech/validator.',
            ],
        ];
    }

    /**
     * @param 'all'|'public'|'bearer' $authFilter
     * @return list<array{method: string, path: string, auth: 'public'|'bearer', scope: string|null, description: string}>
     */
    public function filter(string $authFilter = 'all'): array
    {
        if ($authFilter === 'all') {
            return $this->all();
        }

        return array_values(array_filter(
            $this->all(),
            static fn (array $endpoint): bool => $endpoint['auth'] === $authFilter,
        ));
    }
}
