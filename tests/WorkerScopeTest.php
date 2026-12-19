<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;

final class WorkerScopeTest extends HttpTestCase
{
    public function testSameWorkerFlushesAuthenticatedContextDatabaseAndRequestScope(): void
    {
        $first = $this->ada->request('GET', '/me');
        self::assertSame(200, $first->status);
        $scopes = [];
        $backends = [];
        foreach (range(1, 20) as $index) {
            foreach ([[$this->ada, '1001'], [$this->bohdan, '1002'], [$this->observer, '1003']] as [$client, $id]) {
                $response = $client->request('GET', '/me', extraHeaders: ['X-Player-Id: 9999']);
                self::assertSame(200, $response->status);
                self::assertSame($id, $response->data['player_id']);
                self::assertSame($first->headers['x-worker-id'], $response->headers['x-worker-id']);
                self::assertSame($first->headers['x-worker-pid'], $response->headers['x-worker-pid']);
                self::assertSame('no', $response->headers['x-transaction-active']);
                $scopes[] = $response->headers['x-request-scope'];
                $backends[] = $response->headers['x-database-backend'];
            }
        }
        self::assertCount(60, array_unique($scopes));
        self::assertCount(60, array_unique($backends));
        self::assertSame(401, (new HttpClient())->request('GET', '/me')->status);
        self::assertSame(403, $this->bohdan->request('GET', '/history/1001/balance')->status);
        file_put_contents('reports/worker-reuse.json', json_encode(['requests' => 60, 'worker' => $first->headers['x-worker-id'],
            'pid' => $first->headers['x-worker-pid'], 'scopes' => count(array_unique($scopes)),
            'connections' => count(array_unique($backends))], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    public function testErrorDoesNotLeaveTransactionOrAuthenticatedIdentityInTheWorker(): void
    {
        $command = $this->envelope($this->observer, 'join', ['seat' => 1]);
        self::assertSame(409, $this->observer->request('POST', '/commands', $command)->status);
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        $next = $this->ada->request('GET', '/me');
        self::assertSame(200, $next->status);
        self::assertSame('1001', $next->data['player_id']);
        self::assertSame('no', $next->headers['x-transaction-active']);
        self::assertSame(3000, $next->data['balance']['available']);
    }

    public function testMalformedRequestsAreRejectedWithoutLeakingIntoTheNextRequest(): void
    {
        $command = $this->envelope($this->ada, 'join', ['seat' => 2]);
        $invalid = $command;
        $invalid['kind'] = 'not-a-command';
        self::assertSame(422, $this->ada->request('POST', '/commands', $invalid)->status);
        $invalid = $command;
        $invalid['roomRevision'] = -1;
        self::assertSame(422, $this->ada->request('POST', '/commands', $invalid)->status);
        foreach (['roomRevision', 'itemRevision', 'engineRevision'] as $field) {
            if (isset($command[$field])) {
                $command[$field] = (string) $command[$field];
            }
        }
        self::assertSame(200, $this->ada->request('POST', '/commands', $command)->status);
        $invalidWithdrawal = ['id' => 'fractional-withdrawal', 'chips' => '0.5'];
        self::assertSame(422, $this->ada->request('POST', '/withdrawals', $invalidWithdrawal)->status);
        $validWithdrawal = ['id' => 'integer-withdrawal', 'chips' => '1'];
        self::assertSame(200, $this->ada->request('POST', '/withdrawals', $validWithdrawal)->status);
        $next = $this->bohdan->request('GET', '/me');
        self::assertSame('1002', $next->data['player_id']);
        self::assertSame(3000, $next->data['balance']['available']);
        self::assertSame('no', $next->headers['x-transaction-active']);
    }

    public function testBooleansCannotBecomeAmountsOrRevisions(): void
    {
        $command = $this->envelope($this->ada, 'join', ['seat' => 2]);
        $before = $this->ada->request('GET', '/me')->data;
        $withdraw = ['id' => 'boolean-withdrawal', 'chips' => true];
        self::assertSame(422, $this->ada->request('POST', '/withdrawals', $withdraw)->status);
        foreach (['roomRevision', 'itemRevision', 'engineRevision'] as $field) {
            self::assertSame(422, $this->ada->request('POST', '/commands', [$field => true] + $command)->status);
        }
        self::assertSame($before, $this->ada->request('GET', '/me')->data);
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
    }

    public function testAmountsBeyondExactPrecisionAreRejectedBeforePosting(): void
    {
        $before = $this->ada->request('GET', '/history/1001/balance')->data;
        $withdraw = ['id' => 'overflow-withdrawal', 'chips' => (string) (intdiv(PHP_INT_MAX, 2) + 1)];
        self::assertSame(422, $this->ada->request('POST', '/withdrawals', $withdraw)->status);
        self::assertSame($before, $this->ada->request('GET', '/history/1001/balance')->data);
    }

    public function testMalformedEngineEnvelopeCanBeCorrectedBeforeRetry(): void
    {
        $command = $this->envelope($this->ada, 'join', ['seat' => 2]);
        foreach (['action' => [], 'instanceId' => false, 'arguments' => 'join'] as $key => $value) {
            $invalid = $command;
            $invalid['arguments'][$key] = $value;
            self::assertSame(422, $this->ada->request('POST', '/commands', $invalid)->status);
        }
        self::assertSame(200, $this->ada->request('POST', '/commands', $command)->status);
    }

    public function testInvalidPolicyRangesAreDomainRefusalsWithoutRoomChanges(): void
    {
        $room = $this->ada->request('GET', '/rooms/mixed')->data;
        $command = ['id' => 'bad-policy', 'target' => 'mixed', 'kind' => 'configure-room', 'roomRevision' => $room['revision']];
        foreach ([['unit' => 'credits'], ['min' => '2'], ['max' => false]] as $change) {
            $rule = $change + ['min' => 1, 'max' => 5];
            $command['arguments'] = ['policy' => ['id' => 'mixed', 'visibility' => 'public', 'minItems' => 1, 'maxItems' => 4,
                'engines' => ['slot' => ['minItems' => 0, 'maxItems' => 1, 'baseBetChips' => $rule]]]];
            self::assertSame(409, $this->ada->request('POST', '/commands', $command)->status);
        }
        self::assertSame($room, $this->ada->request('GET', '/rooms/mixed')->data);
    }
}
