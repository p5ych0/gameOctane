<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameOctane\Tests\Support\RestartProbe;
use RuntimeException;

require dirname(__DIR__) . '/vendor/autoload.php';
$probe = new RestartProbe();
match ($argv[1] ?? null) {
    'prepare' => $probe->prepare(),
    'verify' => $probe->verify(),
    default => throw new RuntimeException('Expected prepare or verify.'),
};
