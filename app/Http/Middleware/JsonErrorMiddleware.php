<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/** Converte respostas de erro HTTP e exceções não tratadas em JSON padronizado sem vazar segredos. */
final class JsonErrorMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Psr17Factory $factory,
        private readonly bool $debug = false,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $response = $handler->handle($request);
        } catch (Throwable $exception) {
            $message = $this->debug ? $exception->getMessage() : 'Erro interno do servidor.';

            return $this->jsonError(500, 'internal_error', $message);
        }

        $status = $response->getStatusCode();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if ($status >= 400 && !str_contains($contentType, 'application/json')) {
            $code = match ($status) {
                400 => 'bad_request',
                401 => 'unauthorized',
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                429 => 'rate_limited',
                default => 'http_error',
            };
            $message = match ($status) {
                400 => 'Requisição inválida.',
                401 => 'Não autenticado.',
                403 => 'Acesso negado.',
                404 => 'Recurso não encontrado.',
                405 => 'Método HTTP não permitido.',
                429 => 'Limite de requisições excedido.',
                default => 'Erro ao processar a requisição.',
            };

            $errorResponse = $this->jsonError($status, $code, $message);
            if ($response->hasHeader('Allow')) {
                $errorResponse = $errorResponse->withHeader('Allow', $response->getHeaderLine('Allow'));
            }

            return $errorResponse;
        }

        return $response;
    }

    private function jsonError(int $status, string $code, string $message): ResponseInterface
    {
        $payload = (string) json_encode([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->factory->createStream($payload));
    }
}
