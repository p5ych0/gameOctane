<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\WorkSchedule;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$queue = new WorkSchedule(new PgUnit((new Connection())->open()));
echo count($queue->claim('transfer')) . PHP_EOL;
flush();
sleep(45);
