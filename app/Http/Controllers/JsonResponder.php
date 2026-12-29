<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Helper mínimo para respostas JSON consistentes nos controllers da API. */
final class JsonResponder
{
    /**
     * @param array<string, mixed> $data
     */
    public static function json(Psr17Factory $factory, array $data, int $status = 200): ResponseInterface
    {
        $payload = (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($factory->createStream($payload));
    }

    public static function emptyCheck(ServerRequestInterface $request): bool
    {
        return trim((string) $request->getBody()) === '';
    }
}
