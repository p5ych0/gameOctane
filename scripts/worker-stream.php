<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Storage\Connection;

require getcwd().'/vendor/autoload.php';
require __DIR__.'/LoadObservation.php';
require __DIR__.'/StreamLoad.php';
require __DIR__.'/load-monitor.php';

$load = new StreamLoad((new Connection())->open());
if (($argv[1] ?? null) === 'worker') {
    $load->worker();
} else {
    foreach ([50, 250, 750] as $offset) {
        for ($repeat = 0; $repeat < 3; ++$repeat) {
            $load = new StreamLoad((new Connection())->open());
            echo json_encode(['arrival_offset_ms' => $offset, 'repeat' => $repeat] +
                $load->run(1, 1, $offset, true), JSON_THROW_ON_ERROR).PHP_EOL;
        }
    }
    foreach ([4, 8] as $workers) {
        $load = new StreamLoad((new Connection())->open());
        echo json_encode($load->run($workers, 40, 750), JSON_THROW_ON_ERROR).PHP_EOL;
    }
}
