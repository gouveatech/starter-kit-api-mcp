<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Http\Controllers\HealthController;
use App\Http\Controllers\ItemValidationController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\StatusController;
use App\Http\EndpointCatalog;
use App\Http\Middleware\JsonErrorMiddleware;
use App\Http\Middleware\JsonSecurityHeadersMiddleware;
use App\Http\Middleware\RateLimitMiddleware;
use App\Http\Security\TokenStore;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Framework\FrameworkApplication;
use GouveaTech\Framework\FrameworkPreset;
use GouveaTech\Http\Emitter\SapiResponseEmitter;
use GouveaTech\Http\Factory\SapiRequestFactory;
use GouveaTech\Http\Routing\Router;
use GouveaTech\RateLimiter\Policy\FixedWindowPolicy;
use GouveaTech\RateLimiter\Policy\RateLimitPolicyRegistry;
use GouveaTech\RateLimiter\RateLimiter;
use GouveaTech\RateLimiter\Store\InMemoryRateLimitStore;
use GouveaTech\RateLimiter\Store\RateLimitStoreInterface;
use GouveaTech\Security\Http\SecurityHeaders;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Compõe o Starter Kit API/MCP usando FrameworkPreset, Security, RateLimiter e HTTP.
 */
final class ApiApplication implements RequestHandlerInterface
{
    private function __construct(
        private readonly FrameworkApplication $framework,
        private readonly ConfigRepository $config,
        private readonly EndpointCatalog $catalog,
    ) {
    }

    public static function create(
        string $root,
        Environment $environment,
        ?RateLimitStoreInterface $rateLimitStore = null,
    ): self {
        $config = Settings::load($root, $environment);
        $debug = $config->boolean('app.debug') === true;
        $maxRequests = $config->integer('api.rate_limit.max') ?? 60;
        $windowSeconds = $config->integer('api.rate_limit.window') ?? 60;
        $tokens = new TokenStore($config->string('api.tokens_raw') ?? '');
        $catalog = new EndpointCatalog();

        $factory = new Psr17Factory();
        $container = new Container();
        $container->instance(Psr17Factory::class, $factory);
        $container->instance(TokenStore::class, $tokens);
        $container->instance(EndpointCatalog::class, $catalog);
        $container->instance(HealthController::class, new HealthController($factory));
        $container->instance(StatusController::class, new StatusController($factory, $config));
        $container->instance(MeController::class, new MeController($factory));
        $container->instance(ItemValidationController::class, new ItemValidationController($factory));

        $limiter = new RateLimiter(
            policies: new RateLimitPolicyRegistry([
                new FixedWindowPolicy(RateLimitMiddleware::POLICY_ID, max(1, $maxRequests), max(1, $windowSeconds)),
            ]),
            store: $rateLimitStore ?? new InMemoryRateLimitStore(),
        );

        $routesClosure = require rtrim($root, "\\/") . '/routes/api.php';
        $providersRaw = require rtrim($root, "\\/") . '/bootstrap/providers.php';
        /** @var list<ServiceProvider> $providers */
        $providers = is_array($providersRaw) ? array_values(array_filter($providersRaw, static fn (mixed $p): bool => $p instanceof ServiceProvider)) : [];

        $framework = FrameworkPreset::create(
            configuration: $config,
            container: $container,
            environment: $environment,
            providers: $providers,
            configureRoutes: static function (Router $router, Container $c, ConfigRepository $cfg) use ($routesClosure, $tokens, $factory): void {
                if (is_callable($routesClosure)) {
                    $routesClosure($router, $tokens, $factory);
                }
            },
            httpMiddleware: [
                new JsonSecurityHeadersMiddleware(SecurityHeaders::strictSameOrigin()),
                new JsonErrorMiddleware($factory, $debug),
                new RateLimitMiddleware($limiter, $factory),
            ],
            debug: $debug,
            psr17Factory: $factory,
        );

        // Mantém boot() fora de finally conforme contrato do FrameworkApplication.
        $framework->boot();

        return new self($framework, $config, $catalog);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->framework->httpKernel()->handle($request);
    }

    public function handleGlobals(): void
    {
        $kernel = $this->framework->httpKernel();
        $container = $this->framework->core()->container();
        /** @var SapiRequestFactory $requests */
        $requests = $container->get(SapiRequestFactory::class);
        /** @var SapiResponseEmitter $emitter */
        $emitter = $container->get(SapiResponseEmitter::class);

        $emitter->emit($kernel->handle($requests->fromGlobals()));
    }

    public function config(): ConfigRepository
    {
        return $this->config;
    }

    public function endpointCatalog(): EndpointCatalog
    {
        return $this->catalog;
    }

    public function shutdown(): void
    {
        $this->framework->shutdown();
    }
}
