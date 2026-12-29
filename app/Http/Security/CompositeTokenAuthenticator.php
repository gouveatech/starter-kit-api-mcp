<?php

declare(strict_types=1);

namespace App\Http\Security;

use SensitiveParameter;

/**
 * Autenticador composto: consulta primeiro o repositório persistente (PDO)
 * e, somente quando habilitado explicitamente, recorre ao TokenStore de ambiente.
 */
final class CompositeTokenAuthenticator implements TokenAuthenticatorInterface
{
    public function __construct(
        private readonly ?TokenAuthenticatorInterface $persistent,
        private readonly ?TokenStore $envFallback,
    ) {
    }

    public function authenticate(#[SensitiveParameter] string $plainToken): ?AuthenticatedClient
    {
        if ($plainToken === '') {
            return null;
        }

        if ($this->persistent !== null) {
            $client = $this->persistent->authenticate($plainToken);
            if ($client !== null) {
                return $client;
            }
        }

        if ($this->envFallback !== null) {
            return $this->envFallback->authenticate($plainToken);
        }

        return null;
    }
}
