<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use GouveaTech\Core\Config\ConfigRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class StatusController
{
    public function __construct(
        private readonly Psr17Factory $factory,
        private readonly ConfigRepository $config,
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        return JsonResponder::json($this->factory, [
            'name' => $this->config->string('app.name') ?? 'GouveaTech API/MCP Starter Kit',
            'environment' => $this->config->string('app.env') ?? 'production',
            'phpVersion' => PHP_VERSION,
            'mcpTransport' => 'stdio',
        ]);
    }
}
