<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final class AccessTest extends HttpTestCase
{
    public function testRoomsAndNonCardEnginesRemainIndependentUnderOctane(): void
    {
        self::assertSame(200, $this->ada->request('GET', '/rooms/friends')->status);
        self::assertSame(409, $this->bohdan->request('GET', '/rooms/friends')->status);
        self::assertSame(200, $this->bohdan->request('GET', '/rooms/mixed')->status);
        $before = $this->ada->request('GET', '/items/holdem-one')->data;
        $this->act($this->ada, 'spin', ['stake' => 2], 'slot-one');
        $this->act($this->bohdan, 'bet', ['stake' => 20, 'pocket' => 8], 'roulette-one');
        $this->act($this->ada, 'collect', id: 'slot-one');
        $this->act($this->bohdan, 'resolve', id: 'roulette-one');
        self::assertSame($before, $this->ada->request('GET', '/items/holdem-one')->data);
    }

    public function testBlockingAfterReadinessIsSeenByTheNextRequest(): void
    {
        $this->act($this->ada, 'join', ['seat' => 2]);
        $this->act($this->bohdan, 'join', ['seat' => 5]);
        $this->act($this->ada, 'ready');
        $this->act($this->bohdan, 'ready');
        $command = $this->envelope($this->ada, 'start');
        $this->app->players->profiles->changeStatus(new PlayerId('1002'), ProfileStatus::Blocked);
        $before = $this->app->cards->runtime->store->find('table-holdem-one')->toArray();
        self::assertSame(409, $this->ada->request('POST', '/commands', $command)->status);
        self::assertSame($before, $this->app->cards->runtime->store->find('table-holdem-one')->toArray());
        self::assertSame('no', $this->ada->request('GET', '/me')->headers['x-transaction-active']);
    }
}
