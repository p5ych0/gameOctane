<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;

final class GameFlowTest extends HttpTestCase
{
    public function testHttpMatchSettlesOnceAndWithdrawalDoesNotRepeat(): void
    {
        $start = $this->start();
        $match = $start->data['engine']['data']['match_id'];
        self::assertSame(1800, $this->ada->request('GET', '/me')->data['balance']['available']);
        $fold = $this->envelope($this->ada, 'act', ['action' => 'fold', 'arguments' => []]);
        $result = $this->ada->request('POST', '/commands', $fold);
        self::assertSame(200, $result->status);
        self::assertSame('settling', $result->data['engine']['data']['status']);
        self::assertSame($result->data, $this->ada->request('POST', '/commands', $fold)->data);
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->app->settlements->run($match);
        $this->app->settlements->run($match);
        self::assertSame(2990, $this->ada->request('GET', '/me')->data['balance']['available']);
        self::assertSame(3010, $this->bohdan->request('GET', '/me')->data['balance']['available']);
        $withdrawal = ['id' => 'http-withdrawal', 'chips' => 100];
        $receipt = $this->ada->request('POST', '/withdrawals', $withdrawal);
        self::assertSame(200, $receipt->status);
        self::assertSame($receipt->data, $this->ada->request('POST', '/withdrawals', $withdrawal)->data);
        self::assertSame(2790, $this->ada->request('GET', '/me')->data['balance']['available']);
        $history = $this->ada->request('GET', '/history/1001/games');
        self::assertSame(200, $history->status);
        self::assertCount(1, $history->data['items']);
        self::assertSame(-10, $history->data['items'][0]['net_units']);
        self::assertSame(0, $this->ada->request('GET', '/me')->data['balance']['reserved_play']);
        $next = $this->start();
        self::assertNotSame($match, $next->data['engine']['data']['match_id']);
        $stale = $fold;
        $stale['id'] = 'old-session-new-command';
        self::assertSame(409, $this->ada->request('POST', '/commands', $stale)->status);
    }

    public function testPersonalCardsAndIndependentTablesSurviveAnotherWorker(): void
    {
        $this->start();
        $this->start('holdem-two');
        $one = $this->app->cards->runtime->store->find('table-holdem-one')->match()->toArray();
        $two = $this->app->cards->runtime->store->find('table-holdem-two')->match()->toArray();
        $ada = $this->ada->request('GET', '/items/holdem-one');
        $bohdan = $this->bohdan->request('GET', '/items/holdem-one');
        $observer = $this->observer->request('GET', '/items/holdem-one');
        $first = $ada->data['engine']['data']['game']['structured'];
        $second = $bohdan->data['engine']['data']['game']['structured'];
        self::assertCount(2, $first['own_cards']);
        self::assertSame([], array_intersect($first['own_cards'], $second['own_cards']));
        self::assertSame([], $observer->data['engine']['data']['game']['structured']['own_cards']);
        $peer = new HttpClient(getenv('ADA_TOKEN'), 'http://peer:8000');
        $remote = $peer->request('GET', '/items/holdem-one');
        self::assertSame($ada->data, $remote->data);
        self::assertNotSame($ada->headers['x-worker-id'], $remote->headers['x-worker-id']);
        self::assertSame($one, $this->app->cards->runtime->store->find('table-holdem-one')->match()->toArray());
        $this->act($peer, 'act', ['action' => 'fold', 'arguments' => []]);
        self::assertSame($two, $this->app->cards->runtime->store->find('table-holdem-two')->match()->toArray());
    }

    public function testReconnectRevokesTheOldControllerAndCachedResponse(): void
    {
        $this->start();
        $command = $this->envelope($this->ada, 'act', ['action' => 'call', 'arguments' => []]);
        self::assertSame(200, $this->ada->request('POST', '/commands', $command)->status);
        $replacement = new HttpClient(getenv('REPLACEMENT_TOKEN'));
        $this->act($replacement, 'reconnect');
        self::assertSame(409, $this->ada->request('POST', '/commands', $command)->status);
        $old = $this->ada->request('GET', '/items/holdem-one');
        $current = $replacement->request('GET', '/items/holdem-one');
        self::assertSame([], $old->data['engine']['data']['game']['structured']['own_cards']);
        self::assertCount(2, $current->data['engine']['data']['game']['structured']['own_cards']);
        self::assertSame('replacement', $replacement->request('GET', '/me')->data['controller_id']);
    }
}
