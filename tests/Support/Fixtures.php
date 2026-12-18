<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final readonly class Fixtures
{
    public function seed(): Application
    {
        $connection = (new Connection())->open();
        (new Isolation($connection))->reset();
        $app = new Application($connection);
        $scenario = new Scenario($app);
        $scenario->seed();
        $scenario->player(new PlayerContext(new PlayerId('1003'), 'spectator'), 'Observer', 0);
        $scenario->add();
        $scenario->add('holdem-two');
        $scenario->add('slot-one', 'slot', 'classic', []);
        $scenario->add('roulette-one', 'roulette', 'european', []);
        $scenario->open();
        $scenario->room('friends');
        $scenario->add('preferans', profile: 'preferans-sochi', fields: ['hands' => 1], roomId: 'friends');
        $scenario->open('friends');

        return $app;
    }
}
