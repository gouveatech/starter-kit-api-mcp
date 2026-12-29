<?php

declare(strict_types=1);

namespace App\Http\Security;

/**
 * Repositório fail-closed de tokens Bearer configurados via ambiente.
 * Formato: token|principal|tenantId|scope1,scope2;outro_token|...
 * Compara tokens em tempo constante (hash_equals) e nunca expõe valores brutos.
 */
final class TokenStore
{
    /** @var list<array{hash: string, client: AuthenticatedClient}> */
    private array $entries = [];

    public function __construct(string $rawTokens)
    {
        $records = explode(';', $rawTokens);
        foreach ($records as $record) {
            $trimmed = trim($record);
            if ($trimmed === '') {
                continue;
            }
            $parts = explode('|', $trimmed, 4);
            if (count($parts) !== 4) {
                continue;
            }
            [$token, $principal, $tenantId, $scopesRaw] = array_map('trim', $parts);
            if ($token === '' || $principal === '' || $tenantId === '') {
                continue;
            }
            $scopes = array_values(array_filter(array_map('trim', explode(',', $scopesRaw)), static fn (string $s): bool => $s !== ''));
            $this->entries[] = [
                'hash' => hash('sha256', $token),
                'client' => new AuthenticatedClient($principal, $tenantId, $scopes),
            ];
        }
    }

    public function authenticate(string $plainToken): ?AuthenticatedClient
    {
        if ($plainToken === '' || $this->entries === []) {
            return null;
        }

        $candidateHash = hash('sha256', $plainToken);
        $matched = null;
        foreach ($this->entries as $entry) {
            if (hash_equals($entry['hash'], $candidateHash)) {
                $matched = $entry['client'];
            }
        }

        return $matched;
    }
}
