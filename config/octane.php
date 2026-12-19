<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Laravel\Octane\Events\RequestTerminated;
use P5ych0\GameOctane\Tests\Support\WorkerCoverage;

$config = require InstalledVersions::getInstallPath('laravel/octane') . '/config/octane.php';
$config['server'] = 'swoole';
$config['state_file'] = env('OCTANE_STATE_FILE', '/tmp/game-octane-state.json');

if (extension_loaded('pcov') && getenv('APP_ENV') === 'testing' && getenv('OCTANE_STATE_FILE') !== false) {
    $config['listeners'][RequestTerminated::class][] = WorkerCoverage::class;
}

return $config;
