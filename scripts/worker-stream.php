<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Storage\Connection;

require getcwd().'/vendor/autoload.php';
require __DIR__.'/LoadObservation.php';
require __DIR__.'/StreamLoad.php';
require __DIR__.'/load-monitor.php';

if (($argv[1] ?? null) === 'worker') {
    (new StreamLoad((new Connection())->open()))->worker($argv[2]);
} else {
    for ($repeat = 0; $repeat < 3; ++$repeat) {
        $modes = $repeat % 2 === 0 ? ['sleep', 'notify'] : ['notify', 'sleep'];
        $fallback = new StreamLoad((new Connection())->open());
        echo json_encode(['arrival_offset_ms' => 50, 'repeat' => $repeat] +
            $fallback->run(1, 1, 50, true, 'silent'), JSON_THROW_ON_ERROR) . PHP_EOL;
        unset($fallback);
        foreach ($modes as $mode) {
            foreach ([50, 250, 750] as $offset) {
                $load = new StreamLoad((new Connection())->open());
                echo json_encode(['arrival_offset_ms' => $offset, 'repeat' => $repeat] +
                    $load->run(1, 1, $offset, true, $mode), JSON_THROW_ON_ERROR) . PHP_EOL;
            }
            foreach ([4, 8] as $workers) {
                $load = new StreamLoad((new Connection())->open());
                echo json_encode(['repeat' => $repeat] +
                    $load->run($workers, 40, 750, false, $mode), JSON_THROW_ON_ERROR) . PHP_EOL;
            }
        }
    }
}
