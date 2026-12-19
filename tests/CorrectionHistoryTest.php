<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\Identity\OperationId;

final class CorrectionHistoryTest extends HttpTestCase
{
    public function testOwnerStatementExposesCorrectionTargetWithoutOtherOwners(): void
    {
        $before = $this->ada->request('GET', '/history/1001/balance')->data;
        $original = new OperationId($before['items'][0]['entry_id']);
        self::assertNull($before['items'][0]['correction_of']);
        $book = new MoneyBook($this->app->players->store);
        $book->compensate($original, new OperationId('http-correction'), $this->app->clock->now());
        $book->compensate($original, new OperationId('http-correction'), $this->app->clock->now());
        $result = $this->ada->request('GET', '/history/1001/balance');
        self::assertSame(200, $result->status);
        self::assertCount(2, $result->data['items']);
        self::assertSame($original->value, $result->data['items'][1]['correction_of']);
        self::assertSame(403, $this->bohdan->request('GET', '/history/1001/balance')->status);
    }
}
