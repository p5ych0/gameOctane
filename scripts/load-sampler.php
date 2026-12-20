<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;

require getcwd() . '/vendor/autoload.php';
require __DIR__ . '/LoadSampler.php';

$db = (new Connection())->open();
(new Isolation($db))->requireCurrent();
echo json_encode((new LoadSampler($db, $argv[2] === 'stream'))->run((int) $argv[1]), JSON_THROW_ON_ERROR);
