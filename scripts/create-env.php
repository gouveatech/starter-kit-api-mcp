<?php

declare(strict_types=1);

// Runs once after "composer create-project". It only copies the example file: an existing .env is never
// replaced, and no storage, table or token is created here (that is "php bin/api-admin", run by a person).
$root = dirname(__DIR__);
$path = $root . '/.env';
if (is_link($path)) {
    fwrite(STDERR, "Refusing to use a symbolic link as .env.\n");
    exit(1);
}
if (file_exists($path)) {
    exit(0);
}
$contents = file_get_contents($root . '/.env.example');
if ($contents === false) {
    fwrite(STDERR, "The .env.example file could not be read.\n");
    exit(1);
}
// The file will receive secrets, so it is created readable by its owner only, and never through a link.
umask(0077);
$file = @fopen($path, 'x');
if ($file === false) {
    fwrite(STDERR, "The .env file could not be created. Copy .env.example to .env by hand.\n");
    exit(1);
}
$written = fwrite($file, $contents);
if (!fclose($file) || $written !== strlen($contents)) {
    unlink($path);
    fwrite(STDERR, "The .env file could not be written completely.\n");
    exit(1);
}
fwrite(STDOUT, "Created .env from .env.example. Next: php bin/api-admin setup\n");
