<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use GouveaTech\Security\Http\SecurityHeaders;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Aplica cabeçalhos recomendados de segurança e desabilita cache para respostas JSON. */
final class JsonSecurityHeadersMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly SecurityHeaders $headers,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $this->applyTo($handler->handle($request));
    }

    public function applyTo(ResponseInterface $response): ResponseInterface
    {
        foreach ($this->headers->toArray() as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response->withHeader('Cache-Control', 'no-store');
    }
}
