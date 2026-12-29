<?php

declare(strict_types=1);

/*
 * Creates a project from the distributed files, as a consumer would, and uses it.
 *
 *     php tools/consumer-check.php <composer.phar>                    the archive of HEAD (before publication)
 *     php tools/consumer-check.php <composer.phar> --public=0.1.0     the published version, against tag v0.1.0
 *
 * Works on a new directory under the system temporary directory, which it removes at the end. Every token and
 * database is created by the run and discarded with it.
 */
const PACKAGE = 'gouveatech/starter-kit-api-mcp';

$source = str_replace('\\', '/', dirname(__DIR__));
$arguments = array_values(array_filter((array) ($_SERVER['argv'] ?? []), 'is_string'));
$composer = $arguments[1] ?? '';
$public = null;
if (isset($arguments[2]) && preg_match('/\A--public=(\d+\.\d+\.\d+)\z/', $arguments[2], $match) === 1) {
    $public = $match[1];
}
if (!is_file($composer) || (isset($arguments[2]) && $public === null)) {
    fwrite(STDERR, "php tools/consumer-check.php /path/to/composer.phar [--public=0.1.0]\n");
    exit(2);
}
$composer = str_replace('\\', '/', (string) realpath($composer));
$work = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/api-mcp-consumer-' . bin2hex(random_bytes(8));
if (!mkdir($work . '/composer-home', 0700, true)) {
    fwrite(STDERR, "The working directory could not be created.\n");
    exit(2);
}
// The settings of this machine must not reach the installation under test.
$environment = array_filter(
    getenv(),
    static fn (string $name): bool => preg_match('/\A(?:API|APP|MCP|COMPOSER)_/', $name) !== 1,
    ARRAY_FILTER_USE_KEY,
);
$environment['COMPOSER_HOME'] = $work . '/composer-home';
$environment['COMPOSER_CACHE_DIR'] = $work . '/composer-cache';

final class Report
{
    public static int $failures = 0;
}

function check(bool $condition, string $what): void
{
    if (!$condition) {
        Report::$failures++;
    }
    fwrite(STDOUT, ($condition ? 'ok   - ' : 'FAIL - ') . $what . "\n");
}

/**
 * Runs a command with its input and output in files (an unread pipe would block on Windows).
 *
 * @param list<string> $command
 * @param array<string, string> $environment
 * @return string the standard output
 */
function run(array $command, string $directory, array $environment, string $work, string $input = ''): string
{
    file_put_contents($work . '/in', $input);
    $process = proc_open(
        $command,
        [0 => ['file', $work . '/in', 'r'], 1 => ['file', $work . '/out', 'w'], 2 => ['file', $work . '/err', 'w']],
        $pipes,
        $directory,
        $environment,
        ['bypass_shell' => true],
    );
    if (!is_resource($process)) {
        throw new RuntimeException('A command could not start.');
    }
    $status = proc_close($process);
    $output = (string) file_get_contents($work . '/out');
    if ($status !== 0) {
        $errors = (string) file_get_contents($work . '/err');
        throw new RuntimeException(implode(' ', $command) . " failed with {$status}:\n" . $output . $errors);
    }

    return $output;
}

/** @return array<string, string> SHA-256 of every file, outside what installing and running create */
function files(string $root): array
{
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }
        $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
        if ($relative === '.env' || preg_match('#\A(?:vendor|storage)/#', $relative) === 1) {
            continue;
        }
        $found[$relative] = (string) hash_file('sha256', $file->getPathname());
    }
    ksort($found);

    return $found;
}

/** @param array<string, string> $environment */
function extractArchive(string $source, string $ref, string $target, array $environment, string $work): void
{
    $zipFile = $work . '/dist.zip';
    run(['git', 'archive', '--format=zip', '--output=' . $zipFile, $ref], $source, $environment, $work);
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true || !$zip->extractTo($target) || !$zip->close()) {
        throw new RuntimeException('The archive could not be extracted.');
    }
}

/** @return array<array-key, mixed> */
function decoded(string $json): array
{
    $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($value)) {
        throw new RuntimeException('A JSON object was expected.');
    }

    return $value;
}

/**
 * @param array<string, string> $headers
 * @return array{status: int, type: string, body: string}
 */
function request(string $url, array $headers = [], ?string $body = null): array
{
    $lines = '';
    foreach ($headers as $name => $value) {
        $lines .= "{$name}: {$value}\r\n";
    }
    $context = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => $lines,
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 20,
    ]]);
    $stream = @fopen($url, 'r', false, $context);
    if ($stream === false) {
        return ['status' => 0, 'type' => '', 'body' => ''];
    }
    $meta = stream_get_meta_data($stream);
    $content = (string) stream_get_contents($stream);
    fclose($stream);
    $status = 0;
    $type = '';
    foreach (is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [] as $header) {
        if (!is_string($header)) {
            continue;
        }
        if (preg_match('#\AHTTP/\S+ (\d{3})#', $header, $match) === 1) {
            $status = (int) $match[1];
        } elseif (stripos($header, 'Content-Type:') === 0) {
            $type = trim(substr($header, 13));
        }
    }

    return ['status' => $status, 'type' => $type, 'body' => $content];
}

$server = null;
try {
    $app = $work . '/app';
    $reference = $work . '/reference';
    $create = [PHP_BINARY, $composer, 'create-project', '--no-interaction', '--no-progress', '--prefer-dist'];
    if ($public === null) {
        // The commit is offered to Composer as a package, so the real create-project runs, with its scripts.
        extractArchive($source, 'HEAD', $reference, $environment, $work);
        $manifest = json_decode((string) file_get_contents($reference . '/composer.json'), false, 512, JSON_THROW_ON_ERROR);
        if (!$manifest instanceof stdClass) {
            throw new RuntimeException('composer.json is not a JSON object.');
        }
        $manifest->version = '0.1.0';
        $manifest->dist = ['type' => 'zip', 'url' => $work . '/dist.zip'];
        $repository = json_encode(['type' => 'package', 'package' => $manifest], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        run([...$create, '--repository=' . $repository, PACKAGE, $app, '0.1.0'], $work, $environment, $work);
    } else {
        run([...$create, PACKAGE, $app, $public], $work, $environment, $work);
        extractArchive($source, 'v' . $public, $reference, $environment, $work);
    }

    check(files($app) === files($reference), 'the created project has exactly the distributed files');
    check(!is_dir($app . '/.github') && !is_dir($app . '/tools') && !is_dir($app . '/docs/mission'), 'no CI, release tools or mission reports');
    check(is_file($app . '/LICENSE') && is_file($app . '/SECURITY.md') && is_file($app . '/composer.lock'), 'licence, security policy and lock');
    check(is_file($app . '/.env') && hash_file('sha256', $app . '/.env') === hash_file('sha256', $app . '/.env.example'), '.env copied from the example');
    check((glob($app . '/storage/*') ?: []) === [], 'create-project made no database, table or token');

    $packages = decoded((string) file_get_contents($app . '/vendor/composer/installed.json'))['packages'] ?? null;
    $published = is_array($packages) && $packages !== [];
    foreach (is_array($packages) ? $packages : [] as $package) {
        $dist = is_array($package) && is_array($package['dist'] ?? null) ? $package['dist'] : [];
        $version = is_array($package) && is_string($package['version'] ?? null) ? $package['version'] : 'dev-unknown';
        $published = $published && ($dist['type'] ?? '') === 'zip' && !str_starts_with($version, 'dev-');
    }
    check($published, 'every dependency is a published version');

    $probe = stream_socket_server('tcp://127.0.0.1:0');
    if ($probe === false) {
        throw new RuntimeException('No local port is available.');
    }
    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    // Errors displayed on purpose: the application, not php.ini, has to keep them out of the answers.
    file_put_contents($work . '/in', '');
    $server = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', $address, '-t', $app . '/public', $app . '/public/index.php'],
        [0 => ['file', $work . '/in', 'r'], 1 => ['file', $work . '/server.log', 'a'], 2 => ['file', $work . '/server.log', 'a']],
        $pipes,
        $app,
        $environment,
        ['bypass_shell' => true],
    );
    $base = 'http://' . $address;
    for ($attempt = 0; $attempt < 50 && request($base . '/health')['status'] === 0; $attempt++) {
        usleep(100000);
    }
    // The request limit covers every route, /health too: without its storage everything is refused.
    $early = request($base . '/api/v1/status');
    check(!is_file($app . '/storage/tokens.sqlite') && !is_file($app . '/storage/rate-limit.sqlite'), 'serving requests made no database');
    check($early['status'] === 503, "before the setup the API refuses, fail closed (got {$early['status']})");

    run([PHP_BINARY, 'bin/api-admin', 'setup'], $app, $environment, $work);
    $issued = decoded(run(
        [PHP_BINARY, 'bin/api-admin', 'token:issue', '--principal=synthetic', '--tenant=tenant-alpha', '--scopes=api:read,items:write'],
        $app,
        $environment,
        $work,
    ));
    $token = $issued['plainTextToken'] ?? null;
    if (!is_string($token) || $token === '') {
        throw new RuntimeException('No token was issued.');
    }
    $auth = ['Authorization' => 'Bearer ' . $token];
    $json = $auth + ['Content-Type' => 'application/json'];

    check(request($base . '/health')['status'] === 200, 'liveness after the setup');
    check(request($base . '/api/v1/status')['status'] === 200, 'public status');
    check(request($base . '/api/v1/me')['status'] === 401, 'no token, 401');
    $me = request($base . '/api/v1/me', $auth);
    check($me['status'] === 200 && str_contains($me['body'], 'tenant-alpha'), 'issued token identifies its tenant');
    check(request($base . '/api/v1/me', $auth + ['X-Tenant-Id' => 'tenant-beta'])['status'] === 403, 'another tenant, 403');
    $valid = request($base . '/api/v1/items/validate', $json, '{"name":"Item","email":"a@example.test","quantity":2}');
    check($valid['status'] === 200 && str_contains($valid['body'], '"valid":true'), 'valid item accepted');
    foreach (['broken JSON' => '{"name":', 'empty body' => '', 'a JSON list' => '[1]'] as $what => $body) {
        $answer = request($base . '/api/v1/items/validate', $json, $body);
        check(
            $answer['status'] === 400 && str_starts_with($answer['type'], 'application/json')
                && is_array(json_decode($answer['body'], true)) && !str_contains($answer['body'], 'Stack trace'),
            "{$what}: 400 in JSON, without internals (got {$answer['status']} {$answer['type']})",
        );
    }
    $missing = request($base . '/nothing');
    check($missing['status'] === 404 && str_starts_with($missing['type'], 'application/json'), 'unknown address, 404 in JSON');

    $messages = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}' . "\n"
        . '{"jsonrpc":"2.0","method":"notifications/initialized"}' . "\n"
        . '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"api_health","arguments":{}}}' . "\n";
    $mcp = run([PHP_BINARY, 'bin/mcp-server'], $app, $environment, $work, $messages);
    check(
        substr_count($mcp, '"jsonrpc"') === 2 && str_contains($mcp, '"status":"ok"') && !str_contains($mcp, $token),
        'MCP over stdio answers, without secrets',
    );
    check(!str_contains((string) file_get_contents($work . '/server.log'), $token), 'the token is not in the server output');

    // The checks of the distributed project, run inside it.
    foreach ([
        'the tests pass in the created project' => [PHP_BINARY, 'vendor/bin/phpunit'],
        'static analysis passes in the created project' => [PHP_BINARY, '-d', 'memory_limit=1G', 'vendor/bin/phpstan', 'analyse', '--no-progress'],
        'the external MCP client check passes (Node.js)' => ['node', 'scripts/mcp-client-check.mjs'],
        'no security advisory for the locked dependencies' => [PHP_BINARY, $composer, 'audit', '--locked', '--no-interaction'],
    ] as $what => $command) {
        try {
            run($command, $app, $environment, $work);
            check(true, $what);
        } catch (RuntimeException $failure) {
            fwrite(STDERR, $failure->getMessage() . "\n");
            check(false, $what);
        }
    }

    run([PHP_BINARY, $composer, 'install', '--no-dev', '--no-interaction', '--no-progress'], $app, $environment, $work);
    check(!is_dir($app . '/vendor/phpunit') && !is_dir($app . '/vendor/gouveatech/devtools-mcp'), 'production install without development tools');
    check(request($base . '/api/v1/me', $auth)['status'] === 200, 'the production install serves requests');
} catch (Throwable $failure) {
    Report::$failures++;
    fwrite(STDERR, $failure->getMessage() . "\n");
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    // Only the directory created by this run; Composer marks some files read only on Windows.
    if (preg_match('#/api-mcp-consumer-[a-f0-9]{16}\z#', $work) === 1 && is_dir($work)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $path = $file->getPathname();
            if ($file->isDir() && !$file->isLink()) {
                @rmdir($path);
            } elseif (!@unlink($path)) {
                fwrite(STDERR, "Left behind: {$path}\n");
            }
        }
        @rmdir($work);
    }
}
$failures = Report::$failures;
fwrite(STDOUT, $failures === 0 ? "Consumer check passed.\n" : "Consumer check FAILED: {$failures} item(s).\n");
exit($failures === 0 ? 0 : 1);
