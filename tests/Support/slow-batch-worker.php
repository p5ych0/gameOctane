<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use RuntimeException;

require getcwd() . '/vendor/autoload.php';
$worker = new BackgroundWorker(ProviderMode::Success);
$db = (new Connection())->open();
$starts = 0;
$until = microtime(true) + 70;
do {
    $starts += $worker->poll();
    if (($argv[1] ?? '') === 'once') {
        break;
    }
    if (microtime(true) > $until) {
        throw new RuntimeException('The slow group did not finish within its test budget.');
    }
    usleep(50000);
} while ($db->query("SELECT count(*) FROM provider_remote WHERE operation_id LIKE 'slow-%'")->fetchColumn() < 8);
echo json_encode(['handler_starts' => $starts, 'peak_bytes' => memory_get_peak_usage()], JSON_THROW_ON_ERROR);
