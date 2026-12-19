<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;

final class ReadPageTest extends HttpTestCase
{
    public function testHistoryCursorAndFiltersAcrossServersRemainPersonal(): void
    {
        $this->start();
        $url = '/history/1001/balance?limit=1';
        $first = $this->ada->request('GET', $url);
        self::assertSame(200, $first->status);
        self::assertCount(1, $first->data['items']);
        $cursor = $first->data['next'];
        self::assertSame($first->data['items'][0]['sequence'], $cursor['sequence']);
        $next = $url.'&afterTime='.$cursor['timestamp'].'&afterSequence='.$cursor['sequence'];
        $peer = new HttpClient(getenv('ADA_TOKEN'), 'http://peer:8000');
        $second = $peer->request('GET', $next);
        self::assertSame(200, $second->status);
        self::assertSame('reserve', $second->data['items'][0]['type']);
        self::assertNull($second->data['next']);
        self::assertSame($second->data, $this->ada->request('GET', $url.'&type=reserve&engine=cards')->data);
        self::assertSame(403, $this->bohdan->request('GET', $next)->status);
        self::assertSame(422, $peer->request('GET', $url.'&afterTime=1')->status);
        self::assertSame(422, $peer->request('GET', '/history/1001/games?limit=0')->status);
        self::assertSame(404, $peer->request('GET', '/history/1001/unknown')->status);
        self::assertSame(422, $peer->request('GET', '/history/1001/games?from=2&until=1')->status);
    }

    public function testListingsExposeOnlyPublicMetadataAndEnforceCurrentRoomAccess(): void
    {
        $this->start();
        $url = '/items?limit=1&engine=cards&profile=holdem';
        $first = $this->ada->request('GET', $url);
        self::assertSame(200, $first->status);
        self::assertCount(1, $first->data['items']);
        $item = $first->data['items'][0];
        self::assertSame('holdem-one', $item['id']);
        self::assertSame(['status' => 'running', 'occupied' => 2], $item['engine']['data']);
        $second = $this->observer->request('GET', $url.'&after='.$item['id']);
        self::assertSame('holdem-two', $second->data['items'][0]['id']);
        self::assertSame($second->data, $this->ada->request('GET', $url.'&available=1&freeSeats=6')->data);
        self::assertSame([], $this->observer->request('GET', '/items?room=friends')->data['items']);
        self::assertCount(1, $this->ada->request('GET', '/items?room=friends')->data['items']);
        self::assertSame(422, $this->ada->request('GET', '/items?entryAmount=600')->status);
        self::assertSame(401, (new HttpClient())->request('GET', '/items')->status);
    }

    public function testDealtOwnerCannotRefundBlindsOrBypassRoomRemoval(): void
    {
        $started = $this->start();
        foreach (['cancel', 'close'] as $action) {
            $rejected = $this->ada->request('POST', '/commands', $this->envelope($this->ada, $action));
            self::assertSame(409, $rejected->status);
        }
        self::assertSame($started->data, $this->ada->request('GET', '/items/holdem-one')->data);
        $fold = $this->act($this->ada, 'act', ['action' => 'fold', 'arguments' => []]);
        $this->app->settlements->run($fold->data['engine']['data']['match_id']);
        self::assertSame(2990, $this->ada->request('GET', '/me')->data['balance']['available']);
        self::assertSame(3010, $this->bohdan->request('GET', '/me')->data['balance']['available']);
    }
}
