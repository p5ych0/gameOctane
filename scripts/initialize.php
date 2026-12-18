<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use Composer\InstalledVersions;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;

require dirname(__DIR__) . '/vendor/autoload.php';
(new Isolation((new Connection())->open()))->initialize(file_get_contents(InstalledVersions::getInstallPath('p5ych0/game-integration') . '/schema.sql'));
echo "Initialized only the empty guarded Octane test database.\n";
