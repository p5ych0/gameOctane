<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GameOctane\Tests\Support\ParallelHttp;
use P5ych0\GameOctane\Tests\Support\HttpResponse;

final class ConcurrencyTest extends HttpTestCase
{
    public function testIndependentOctaneWorkersCannotClaimTheSameSeat(): void
    {
        $first = $this->envelope($this->ada, 'join', ['seat' => 2]);
        $second = $this->envelope($this->bohdan, 'join', ['seat' => 2]);
        $responses = (new ParallelHttp())->commands($first, $second);
        $statuses = array_map(static fn (HttpResponse $response): int => $response->status, $responses);
        sort($statuses);
        self::assertSame([200, 409], $statuses);
        self::assertCount(1, $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        $a = $this->ada->request('GET', '/me')->data['balance'];
        $b = $this->bohdan->request('GET', '/me')->data['balance'];
        self::assertSame(4800, $a['available'] + $b['available']);
        self::assertSame(1200, $a['reserved_play'] + $b['reserved_play']);
    }
}
