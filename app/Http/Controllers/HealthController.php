<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HealthController
{
    public function __construct(
        private readonly Psr17Factory $factory,
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        return JsonResponder::json($this->factory, [
            'status' => 'ok',
        ]);
    }
}
