<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use Composer\InstalledVersions;

require dirname(__DIR__) . '/vendor/autoload.php';
echo json_encode(['php' => PHP_VERSION, 'swoole' => phpversion('swoole'),
    'laravel' => InstalledVersions::getPrettyVersion('laravel/framework'), 'octane' => InstalledVersions::getPrettyVersion('laravel/octane'),
    'http_coroutines' => false, 'workers_per_server' => 1, 'server_instances' => 2], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
