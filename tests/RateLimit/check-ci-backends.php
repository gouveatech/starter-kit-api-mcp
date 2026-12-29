<?php

declare(strict_types=1);

use App\Bootstrap\ApiApplication;
use App\Bootstrap\Settings;
use App\Http\Security\PdoTokenRepository;
use App\Infrastructure\Database\PdoConnectionFactory;
use App\Infrastructure\RateLimit\RateLimitStoreFactory;
use GouveaTech\Core\Environment\Environment;
use Nyholm\Psr7\ServerRequest;

if (getenv('GT_P2_BACKEND_CI') !== '1') {
    fwrite(STDERR, "Run only with the disposable CI services.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$mysql = [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'starter_fixture',
    'username' => 'starter_fixture',
    'password' => 'synthetic-ci-password',
];
$vars = [
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'API_RATE_LIMIT_MAX' => '1',
    'API_RATE_LIMIT_WINDOW' => '60',
    'API_RATE_LIMIT_REDIS_DATABASE' => '1',
    'API_TOKENS_DRIVER' => 'mysql',
];
foreach ($mysql as $key => $value) {
    $vars['API_TOKENS_MYSQL_' . strtoupper($key)] = (string) $value;
    $vars['API_RATE_LIMIT_MYSQL_' . strtoupper($key)] = (string) $value;
}

function requireCondition(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("Failed backend check: " . $label);
    }
}

function requestStatus(string $root, Environment $env, ServerRequest $request): int
{
    $app = ApiApplication::create($root, $env);
    try {
        return $app->handle($request)->getStatusCode();
    } finally {
        $app->shutdown();
    }
}

$tokens = new PdoTokenRepository(PdoConnectionFactory::mysql($mysql));
$tokens->createSchema();
$old = $tokens->issue('fixture', 'tenant-alpha', ['api:read']);
$new = $tokens->rotate($old->record->id);

foreach (['mysql', 'redis'] as $driver) {
    $env = new Environment($vars + ['API_RATE_LIMIT_DRIVER' => $driver]);
    $store = RateLimitStoreFactory::create(Settings::load($root, $env));
    RateLimitStoreFactory::createSchema($store);
    $health = new ServerRequest('GET', '/health');
    requireCondition(requestStatus($root, $env, $health) === 200, "$driver allows the first request");
    requireCondition(requestStatus($root, $env, $health) === 429, "$driver persists across connections");

    $oldRequest = new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . $old->plainTextToken],
        null, '1.1', ['REMOTE_ADDR' => '192.0.2.10']);
    $newRequest = new ServerRequest('GET', '/api/v1/me', ['Authorization' => 'Bearer ' . $new->plainTextToken],
        null, '1.1', ['REMOTE_ADDR' => '192.0.2.11']);
    requireCondition(requestStatus($root, $env, $oldRequest) === 401, "$driver refuses the previous token");
    requireCondition(requestStatus($root, $env, $newRequest) === 200, "$driver accepts the replacement token");
}

$vars['API_RATE_LIMIT_REDIS_DATABASE'] = '-1';
$badRedis = new Environment($vars + ['API_RATE_LIMIT_DRIVER' => 'redis']);
requireCondition(requestStatus($root, $badRedis, new ServerRequest('GET', '/health')) === 503,
    'invalid Redis database fails closed');
echo "Disposable MySQL and Redis backend checks passed.\n";
