<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$targets = [
    $root . '/app',
    $root . '/bootstrap',
    $root . '/config',
    $root . '/public',
    $root . '/routes',
    $root . '/scripts',
    $root . '/tests',
    $root . '/bin/mcp-server',
    $root . '/bin/api-admin',
];

$files = [];
foreach ($targets as $target) {
    if (is_file($target)) {
        $files[] = $target;
        continue;
    }
    if (!is_dir($target)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $entry) {
        if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
            continue;
        }
        if (strtolower($entry->getExtension()) === 'php') {
            $files[] = $entry->getPathname();
        }
    }
}

sort($files);
$failures = 0;

foreach ($files as $file) {
    $output = [];
    $exitCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $output, $exitCode);
    if ($exitCode !== 0) {
        fwrite(STDERR, implode(PHP_EOL, $output) . PHP_EOL);
        $failures++;
    }
}

echo sprintf("Lint OK: %d arquivo(s) verificado(s), %d falha(s).\n", count($files), $failures);
exit($failures === 0 ? 0 : 1);
