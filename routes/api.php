<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use App\Http\Controllers\ItemValidationController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\StatusController;
use App\Http\Middleware\BearerAuthMiddleware;
use App\Http\Security\ApiAuthorizationGuard;
use App\Http\Security\TokenAuthenticatorInterface;
use GouveaTech\Http\Routing\ControllerAction;
use GouveaTech\Http\Routing\Router;
use Nyholm\Psr7\Factory\Psr17Factory;

return static function (
    Router $router,
    TokenAuthenticatorInterface $tokens,
    Psr17Factory $factory,
    ApiAuthorizationGuard $authorization,
): void {
    // Rotas públicas.
    $router->get('/health', new ControllerAction(HealthController::class, 'show'))->name('health');
    $router->get('/api/v1/status', new ControllerAction(StatusController::class, 'show'))->name('api.status');

    // Rotas protegidas por Bearer Token, fronteira multitenant e escopo (gouveatech/authorization).
    $router->get('/api/v1/me', new ControllerAction(MeController::class, 'show'))
        ->middleware(new BearerAuthMiddleware($tokens, $factory, 'api:read', $authorization))
        ->name('api.me');

    $router->post('/api/v1/items/validate', new ControllerAction(ItemValidationController::class, 'store'))
        ->middleware(new BearerAuthMiddleware($tokens, $factory, 'items:write', $authorization))
        ->name('api.items.validate');
};
