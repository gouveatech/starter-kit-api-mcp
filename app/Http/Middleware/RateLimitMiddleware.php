<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use GouveaTech\RateLimiter\RateLimitContext;
use GouveaTech\RateLimiter\RateLimiterInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Aplica rate limiting via gouveatech/rate-limiter com respostas 429 em JSON. */
final class RateLimitMiddleware implements MiddlewareInterface
{
    public const POLICY_ID = 'api.default';

    public function __construct(
        private readonly RateLimiterInterface $limiter,
        private readonly Psr17Factory $factory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $serverParams = $request->getServerParams();
        $remoteAddr = is_string($serverParams['REMOTE_ADDR'] ?? null) ? $serverParams['REMOTE_ADDR'] : 'local';
        $subject = 'ip-' . substr(hash('sha256', $remoteAddr), 0, 24);
        $decision = $this->limiter->consume(self::POLICY_ID, RateLimitContext::singleTenant('api', $subject));

        if (!$decision->isAllowed()) {
            $retryAfter = $decision->retryAfterSeconds ?? 1;
            $payload = (string) json_encode([
                'error' => [
                    'code' => 'rate_limited',
                    'message' => 'Limite de requisições excedido.',
                    'retryAfterSeconds' => $retryAfter,
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return $this->factory->createResponse(429)
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader('Retry-After', (string) $retryAfter)
                ->withHeader('X-RateLimit-Limit', (string) $decision->limit)
                ->withHeader('X-RateLimit-Remaining', '0')
                ->withBody($this->factory->createStream($payload));
        }

        return $handler->handle($request)
            ->withHeader('X-RateLimit-Limit', (string) $decision->limit)
            ->withHeader('X-RateLimit-Remaining', (string) $decision->remaining);
    }
}
