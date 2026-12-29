<?php

declare(strict_types=1);

namespace App\Http\Security;

use SensitiveParameter;

/** Contrato de autenticação de tokens Bearer (fail-closed). */
interface TokenAuthenticatorInterface
{
    public function authenticate(#[SensitiveParameter] string $plainToken): ?AuthenticatedClient;
}
