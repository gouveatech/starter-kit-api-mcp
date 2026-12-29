<?php

declare(strict_types=1);

namespace App\Bootstrap;

use GouveaTech\Core\Environment\Environment;

/** Carrega variáveis de ambiente do processo e de um arquivo .env opcional (sem sobrescrever o ambiente real). */
final class EnvironmentLoader
{
    public static function forProject(string $root): Environment
    {
        $values = [];

        $envFile = rtrim($root, "\\/") . '/.env';
        if (is_file($envFile) && is_readable($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                        continue;
                    }
                    [$key, $value] = explode('=', $trimmed, 2);
                    $key = trim($key);
                    $value = trim($value);
                    if ($key === '') {
                        continue;
                    }
                    if (
                        strlen($value) >= 2
                        && (($value[0] === '"' && $value[strlen($value) - 1] === '"')
                            || ($value[0] === "'" && $value[strlen($value) - 1] === "'"))
                    ) {
                        $value = substr($value, 1, -1);
                    }
                    $values[$key] = $value;
                }
            }
        }

        foreach (getenv() as $key => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
                $values[$key] = $value;
            }
        }
        foreach ($_ENV as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
                $values[$key] = $value;
            }
        }

        return new Environment($values);
    }
}
