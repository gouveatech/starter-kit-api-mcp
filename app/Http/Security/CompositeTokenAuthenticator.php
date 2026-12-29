<?php

declare(strict_types=1);

namespace App\Http\Security;

use Closure;
use SensitiveParameter;

/**
 * Autenticador composto: consulta primeiro o repositório persistente (PDO)
 * e, somente quando habilitado explicitamente, recorre ao TokenStore de ambiente.
 */
final class CompositeTokenAuthenticator implements TokenAuthenticatorInterface
{
    /** @param TokenAuthenticatorInterface|Closure(): (?TokenAuthenticatorInterface)|null $persistent */
    public function __construct(
        private readonly TokenAuthenticatorInterface|Closure|null $persistent,
        private readonly ?TokenStore $envFallback,
    ) {
    }

    public function authenticate(#[SensitiveParameter] string $plainToken): ?AuthenticatedClient
    {
        if ($plainToken === '') {
            return null;
        }

        $persistent = $this->persistent instanceof Closure ? ($this->persistent)() : $this->persistent;
        if ($persistent !== null) {
            $client = $persistent->authenticate($plainToken);
            if ($client !== null) {
                return $client;
            }
        }

        if ($this->envFallback !== null && preg_match('/\Agtapi_[a-f0-9]{64}\z/', trim($plainToken)) !== 1) {
            return $this->envFallback->authenticate($plainToken);
        }

        return null;
    }
}
