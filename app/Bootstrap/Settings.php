<?php

declare(strict_types=1);

namespace App\Bootstrap;

use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Environment\Environment;
use RuntimeException;

/** Carrega os arquivos config/*.php para o ConfigRepository do GouveaTech Core. */
final class Settings
{
    public static function load(string $root, Environment $environment): ConfigRepository
    {
        $configDir = rtrim($root, "\\/") . '/config';
        if (!is_dir($configDir)) {
            throw new RuntimeException('Diretório de configuração ausente.');
        }

        $items = [];
        $files = glob($configDir . '/*.php');
        if ($files === false) {
            throw new RuntimeException('Não foi possível listar arquivos de configuração.');
        }
        sort($files);

        foreach ($files as $file) {
            $name = basename($file, '.php');
            /** @var mixed $loaded */
            $loaded = require $file;
            if (is_callable($loaded)) {
                $loaded = $loaded($environment);
            }
            if (!is_array($loaded)) {
                throw new RuntimeException(sprintf('Arquivo de configuração inválido: %s', $name));
            }
            $items[$name] = $loaded;
        }

        return new ConfigRepository($items);
    }
}
