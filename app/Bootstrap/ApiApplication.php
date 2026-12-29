<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Http\Controllers\HealthController;
use App\Http\Controllers\ItemValidationController;
use App\Http\Controllers\JsonResponder;
use App\Http\Controllers\MeController;
use App\Http\Controllers\StatusController;
use App\Http\EndpointCatalog;
use App\Http\Middleware\JsonErrorMiddleware;
use App\Http\Middleware\JsonSecurityHeadersMiddleware;
use App\Http\Middleware\RateLimitMiddleware;
use App\Http\Security\ApiAuthorizationGuard;
use App\Http\Security\CompositeTokenAuthenticator;
use App\Http\Security\PdoTokenRepository;
use App\Http\Security\TokenAuthenticatorInterface;
use App\Http\Security\TokenStore;
use App\Infrastructure\Database\PdoConnectionFactory;
use App\Infrastructure\RateLimit\RateLimitStoreFactory;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Framework\FrameworkApplication;
use GouveaTech\Framework\FrameworkPreset;
use GouveaTech\Http\Emitter\SapiResponseEmitter;
use GouveaTech\Http\Exception\BadRequestException;
use GouveaTech\Http\Exception\PayloadTooLargeException;
use GouveaTech\Http\Factory\SapiRequestFactory;
use GouveaTech\Http\Routing\Router;
use GouveaTech\RateLimiter\Policy\FixedWindowPolicy;
use GouveaTech\RateLimiter\Policy\RateLimitPolicyRegistry;
use GouveaTech\RateLimiter\RateLimiter;
use GouveaTech\RateLimiter\Store\RateLimitStoreInterface;
use GouveaTech\Security\Http\SecurityHeaders;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Compõe o Starter Kit API/MCP usando FrameworkPreset, Security, RateLimiter,
 * Authorization, Multitenant e HTTP.
 */
final class ApiApplication implements RequestHandlerInterface
{
    private function __construct(
        private readonly FrameworkApplication $framework,
        private readonly ConfigRepository $config,
        private readonly EndpointCatalog $catalog,
        private readonly JsonSecurityHeadersMiddleware $securityHeaders,
    ) {
    }

    public static function create(
        string $root,
        Environment $environment,
        ?RateLimitStoreInterface $rateLimitStore = null,
        ?TokenAuthenticatorInterface $tokenAuthenticator = null,
    ): self {
        $config = Settings::load($root, $environment);
        $debug = $config->boolean('app.debug') === true;
        $maxRequests = $config->integer('api.rate_limit.max') ?? 60;
        $windowSeconds = $config->integer('api.rate_limit.window') ?? 60;

        $authenticator = $tokenAuthenticator ?? self::buildTokenAuthenticator($config);
        $authorization = new ApiAuthorizationGuard();
        $catalog = new EndpointCatalog();

        $factory = new Psr17Factory();
        $securityHeaders = new JsonSecurityHeadersMiddleware(SecurityHeaders::strictSameOrigin());
        $container = new Container();
        $container->instance(Psr17Factory::class, $factory);
        $container->instance(TokenAuthenticatorInterface::class, $authenticator);
        $container->instance(ApiAuthorizationGuard::class, $authorization);
        $container->instance(EndpointCatalog::class, $catalog);
        $container->instance(HealthController::class, new HealthController($factory));
        $container->instance(StatusController::class, new StatusController($factory, $config));
        $container->instance(MeController::class, new MeController($factory));
        $container->instance(ItemValidationController::class, new ItemValidationController($factory, $authorization));

        $limiter = static function () use ($config, $rateLimitStore, $maxRequests, $windowSeconds): RateLimiter {
            static $instance = null;

            if ($instance instanceof RateLimiter) {
                return $instance;
            }
            return $instance = new RateLimiter(
                policies: new RateLimitPolicyRegistry([
                    new FixedWindowPolicy(RateLimitMiddleware::POLICY_ID, max(1, $maxRequests), max(1, $windowSeconds)),
                ]),
                store: $rateLimitStore ?? RateLimitStoreFactory::create($config, requireInitialized: true),
            );
        };

        $routesClosure = require rtrim($root, "\\/") . '/routes/api.php';
        $providersRaw = require rtrim($root, "\\/") . '/bootstrap/providers.php';
        /** @var list<ServiceProvider> $providers */
        $providers = is_array($providersRaw) ? array_values(array_filter($providersRaw, static fn (mixed $p): bool => $p instanceof ServiceProvider)) : [];

        $framework = FrameworkPreset::create(
            configuration: $config,
            container: $container,
            environment: $environment,
            providers: $providers,
            configureRoutes: static function (Router $router, Container $c, ConfigRepository $cfg) use ($routesClosure, $authenticator, $factory, $authorization): void {
                if (is_callable($routesClosure)) {
                    $routesClosure($router, $authenticator, $factory, $authorization);
                }
            },
            httpMiddleware: [
                $securityHeaders,
                new JsonErrorMiddleware($factory, $debug),
                new RateLimitMiddleware($limiter, $factory),
            ],
            debug: $debug,
            psr17Factory: $factory,
        );

        // Mantém boot() fora de finally conforme contrato do FrameworkApplication.
        $framework->boot();

        return new self($framework, $config, $catalog, $securityHeaders);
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

        try {
            $response = $kernel->handle($requests->fromGlobals());
        } catch (Throwable $failure) {
            // A request rejected by the SAPI factory never reaches the HTTP middleware.
            [$status, $code, $message] = match (true) {
                $failure instanceof BadRequestException => [400, 'bad_request', 'Requisição inválida.'],
                $failure instanceof PayloadTooLargeException => [413, 'payload_too_large', 'Corpo da requisição excede o limite permitido.'],
                default => [500, 'internal_error', 'Erro interno do servidor.'],
            };
            /** @var Psr17Factory $factory */
            $factory = $container->get(Psr17Factory::class);
            $response = $this->securityHeaders->applyTo(JsonResponder::json($factory, [
                'error' => ['code' => $code, 'message' => $message],
            ], $status));
        }
        $emitter->emit($response);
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

    private static function buildTokenAuthenticator(ConfigRepository $config): TokenAuthenticatorInterface
    {
        $driver = strtolower(trim($config->string('api.tokens.driver') ?? 'sqlite'));
        $allowEnvFallback = $config->boolean('api.tokens.allow_env_fallback') === true;
        $rawEnvTokens = $config->string('api.tokens_raw') ?? '';

        $persistent = static function () use ($driver, $config): ?TokenAuthenticatorInterface {
            static $repository = null;
            if ($repository instanceof PdoTokenRepository) {
                return $repository;
            }
            if ($driver === 'env') {
                return null;
            }
            if (!in_array($driver, ['sqlite', 'mysql'], true)) {
                throw new InvalidArgumentException('Driver de tokens não suportado.');
            }
            $sqlitePath = trim($config->string('api.tokens.sqlite_path') ?? '');
            if ($driver === 'sqlite' && !is_file($sqlitePath)) {
                return null;
            }
            /** @var array<string, mixed> $mysqlConfig */
            $mysqlConfig = is_array($config->get('api.tokens.mysql')) ? $config->get('api.tokens.mysql') : [];
            $prefix = $config->string('api.tokens.table_prefix') ?? 'gta_';

            return $repository = new PdoTokenRepository(PdoConnectionFactory::create($driver, $sqlitePath, $mysqlConfig), $prefix);
        };
        $envFallback = ($allowEnvFallback && trim($rawEnvTokens) !== '') ? new TokenStore($rawEnvTokens) : null;

        return new CompositeTokenAuthenticator($persistent, $envFallback);
    }
}
