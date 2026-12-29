<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use GouveaTech\RateLimiter\RateLimitContext;
use GouveaTech\RateLimiter\RateLimitDecisionStatus;
use GouveaTech\RateLimiter\RateLimiterInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/** Aplica rate limiting fail-closed via gouveatech/rate-limiter com respostas 429/503 em JSON. */
final class RateLimitMiddleware implements MiddlewareInterface
{
    public const POLICY_ID = 'api.default';

    /** @param RateLimiterInterface|Closure(): RateLimiterInterface $limiter */
    public function __construct(
        private readonly RateLimiterInterface|Closure $limiter,
        private readonly Psr17Factory $factory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $serverParams = $request->getServerParams();
        $remoteAddr = is_string($serverParams['REMOTE_ADDR'] ?? null) ? $serverParams['REMOTE_ADDR'] : 'local';
        $subject = 'ip-' . substr(hash('sha256', $remoteAddr), 0, 24);

        try {
            $limiter = $this->limiter instanceof Closure ? ($this->limiter)() : $this->limiter;
            $decision = $limiter->consume(self::POLICY_ID, RateLimitContext::singleTenant('api', $subject));
        } catch (Throwable) {
            return $this->jsonResponse(503, [
                'error' => [
                    'code' => 'rate_limit_unavailable',
                    'message' => 'Serviço de limitação de taxa temporariamente indisponível.',
                ],
            ]);
        }

        if ($decision->status === RateLimitDecisionStatus::UNAVAILABLE) {
            return $this->jsonResponse(503, [
                'error' => [
                    'code' => 'rate_limit_unavailable',
                    'message' => 'Serviço de limitação de taxa temporariamente indisponível.',
                ],
            ]);
        }

        if (!$decision->isAllowed()) {
            $retryAfter = $decision->retryAfterSeconds ?? 1;

            return $this->jsonResponse(429, [
                'error' => [
                    'code' => 'rate_limited',
                    'message' => 'Limite de requisições excedido.',
                    'retryAfterSeconds' => $retryAfter,
                ],
            ])
                ->withHeader('Retry-After', (string) $retryAfter)
                ->withHeader('X-RateLimit-Limit', (string) $decision->limit)
                ->withHeader('X-RateLimit-Remaining', '0');
        }

        return $handler->handle($request)
            ->withHeader('X-RateLimit-Limit', (string) $decision->limit)
            ->withHeader('X-RateLimit-Remaining', (string) $decision->remaining);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonResponse(int $status, array $body): ResponseInterface
    {
        $payload = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->factory->createStream($payload));
    }
}
