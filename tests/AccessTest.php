<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final class AccessTest extends HttpTestCase
{
    public function testWaitingGrantDoesNotSurviveRevocationOnEitherWorker(): void
    {
        $peer = new HttpClient(getenv('BOHDAN_TOKEN'), 'http://peer:8000');
        $url = '/items?room=friends&limit=1';
        self::assertSame([], $peer->request('GET', $url)->data['items']);
        $room = $this->ada->request('GET', '/rooms/friends')->data;
        $grant = $this->ada->request('POST', '/commands', [
            'id' => 'grant', 'kind' => 'invite', 'target' => 'friends', 'roomRevision' => $room['revision'],
            'arguments' => ['id' => 'guest', 'playerId' => '1002', 'expiresAt' => time() + 600],
        ]);
        self::assertSame(200, $grant->status);
        self::assertSame('preferans', $peer->request('GET', $url)->data['items'][0]['id']);
        $join = $this->envelope($peer, 'join', ['seat' => 2], 'preferans');
        self::assertSame(200, $peer->request('POST', '/commands', $join)->status);
        $room = $this->ada->request('GET', '/rooms/friends')->data;
        $revoke = $this->ada->request('POST', '/commands', [
            'id' => 'revoke', 'kind' => 'revoke', 'target' => 'friends', 'roomRevision' => $room['revision'],
            'arguments' => ['id' => 'guest'],
        ]);
        self::assertSame(200, $revoke->status);
        $maintenance = new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit)));
        $maintenance->expire(new ItemId('preferans'));
        foreach ([$peer, $this->bohdan] as $guest) {
            self::assertSame([], $guest->request('GET', $url)->data['items']);
            self::assertSame(409, $guest->request('POST', '/commands', $join)->status);
            self::assertSame(409, $guest->request('GET', '/items/preferans')->status);
        }
        self::assertSame([], $this->ada->request('GET', '/items/preferans')->data['engine']['data']['seats']);
    }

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
        $owner = $this->ada->request('GET', '/items/holdem-one');
        self::assertSame(200, $owner->status);
        self::assertNotContains('start', $owner->data['engine']['data']['actions']);
        $before = $this->app->cards->runtime->store->find('table-holdem-one')->toArray();
        self::assertSame(409, $this->ada->request('POST', '/commands', $command)->status);
        self::assertSame($before, $this->app->cards->runtime->store->find('table-holdem-one')->toArray());
        self::assertSame('no', $this->ada->request('GET', '/me')->headers['x-transaction-active']);
    }
}
