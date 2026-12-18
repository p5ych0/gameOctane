<?php

declare(strict_types=1);

use Composer\InstalledVersions;

$config = require InstalledVersions::getInstallPath('laravel/octane') . '/config/octane.php';
$config['server'] = 'swoole';
$config['state_file'] = env('OCTANE_STATE_FILE', '/tmp/game-octane-state.json');

return $config;
