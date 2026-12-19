<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameOctane\Tests\Support\BackgroundProbe;
use RuntimeException;

require dirname(__DIR__) . '/vendor/autoload.php';

$probe = new BackgroundProbe();
match ($argv[1] ?? null) {
    'prepare' => $probe->prepare(),
    'first-pass' => $probe->verifyFirstPass(),
    'recovery' => $probe->verifyRecovery(),
    default => throw new RuntimeException('Expected prepare, first-pass or recovery.'),
};
