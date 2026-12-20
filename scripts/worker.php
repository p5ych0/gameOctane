<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use P5ych0\GameOctane\Runtime\WorkerIdentity;
use P5ych0\GameOctane\Tests\Support\WorkerCoverage;
use RuntimeException;
use function pcov\start;

require dirname(__DIR__) . '/vendor/autoload.php';
$coverage = extension_loaded('pcov');
if ($coverage) {
    start();
}
$mode = ProviderMode::from(getenv('DEMO_PROVIDER_MODE') ?: ProviderMode::Success->value);
$worker = new BackgroundWorker($mode);
$identity = (new WorkerIdentity())->id;
if (file_put_contents('reports/background-workers.txt', $identity . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
    throw new RuntimeException('Could not record the worker identity.');
}
// Disposable recovery test only. The optional observer runs after the handler commits.
$observer = null;
if (getenv('APP_ENV') === 'testing' && getenv('DR_AFTER_COMMIT') === '1') {
    $observer = static function (string $kind): void {
        if ($kind === 'settlement') {
            $unit = new PgUnit((new Connection())->open());
            $unit->connection()->exec('SELECT pg_advisory_lock(83003); SELECT pg_sleep(60)');
        }
    };
}
while (true) {
    $processed = $worker->poll($observer);
    if ($coverage) {
        (new WorkerCoverage())->save('background');
    }
    if ($processed === 0) {
        sleep(1);
    }
}
