<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferStatus;

final class FinancialIdentifiersTest extends HttpTestCase
{
    public function testWholeAndHalfChipsCanBeWithdrawnWithoutRoundingBeforeClosure(): void
    {
        $s = new Scenario($this->app);
        $id = $s->second->player;
        $whole = ['id' => 'first-chip', 'chips' => 1];
        $original = $this->bohdan->request('POST', '/withdrawals', $whole);
        self::assertSame('succeeded', $original->data['status']);
        $same = ['id' => $whole['id'], 'units' => '2'];
        self::assertSame($original->data, $this->bohdan->request('POST', '/withdrawals', $same)->data);
        $odd = ['id' => 'almost-all', 'units' => 2997];
        self::assertSame('succeeded', $this->bohdan->request('POST', '/withdrawals', $odd)->data['status']);
        self::assertSame(1, $s->balance($s->second)->available->units);
        $last = ['id' => 'last-half-chip', 'units' => 1];
        self::assertSame('succeeded', $this->bohdan->request('POST', '/withdrawals', $last)->data['status']);
        self::assertSame(0, $s->balance($s->second)->total()->units);
        $this->app->players->profiles->changeStatus($id, ProfileStatus::Closed);
        $replay = $this->bohdan->request('POST', '/withdrawals', $last);
        self::assertSame(409, $replay->status);
        self::assertArrayNotHasKey('ledger_entries', $replay->data);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testBlockedPlayerCannotTriggerDeliveryOrReadReceiptsButWorkerCanFinish(): void
    {
        $s = new Scenario($this->app);
        $players = $this->app->players;
        $request = $s->withdraw($s->second, 1, 'pending');
        $players->profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        foreach (['pending', 'new'] as $id) {
            $response = $this->bohdan->request('POST', '/withdrawals', ['id' => $id, 'chips' => 1]);
            self::assertSame(409, $response->status);
            self::assertArrayNotHasKey('ledger_entries', $response->data);
        }
        self::assertSame(0, $players->store->read(RecordKind::Outbox, 'pending')['attempts']);
        self::assertNull($players->store->read(RecordKind::Outbox, 'new'));
        self::assertSame(TransferStatus::Succeeded, $players->worker->dispatch($request->id)->status);
        self::assertSame(2998, $s->balance($s->second)->total()->units);
        (new LedgerAudit($players->store))->verify();
    }

    public function testOnePositiveIntegerDenominationIsRequiredBeforeIntent(): void
    {
        $store = $this->app->players->store;
        $before = $store->scan(RecordKind::Outbox);
        $invalid = [[], ['chips' => 1, 'units' => 2], ['chips' => 1, 'units' => null], ['units' => 1, 'chips' => null]];
        foreach ([0, -1, true, 1.5, '2.5', '1e2', PHP_INT_MAX . '0'] as $units) {
            $invalid[] = ['units' => $units];
        }
        foreach ($invalid as $fields) {
            $response = $this->ada->request('POST', '/withdrawals', ['id' => 'invalid'] + $fields);
            self::assertSame(422, $response->status);
        }
        self::assertSame($before, $store->scan(RecordKind::Outbox));
    }

    public function testWithdrawalIdsRoundTripByteExactlyOnBothServers(): void
    {
        $peer = new HttpClient(getenv('ADA_TOKEN'), 'http://peer:8000');
        $prefix = str_repeat('a', 121);
        foreach ([$prefix, $prefix.'a', $prefix.'abcdefg', str_repeat('Ж', 64)] as $id) {
            $payload = ['id' => $id, 'chips' => 10];
            $reply = $this->ada->request('POST', '/withdrawals', $payload);
            self::assertSame(200, $reply->status);
            self::assertSame('succeeded', $reply->data['status']);
            self::assertSame($id, $reply->data['operation_id']);
            self::assertSame($reply->data, $peer->request('POST', '/withdrawals', $payload)->data);
            self::assertSame($id, $this->app->players->provider->status(new OperationId($id))->providerRef);
            $payload['chips'] = 11;
            self::assertSame(409, $peer->request('POST', '/withdrawals', $payload)->status);
        }
        $balance = $this->ada->request('GET', '/me')->data['balance'];
        self::assertSame(2920, $balance['available']);
        self::assertSame(0, $balance['reserved_withdrawal']);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testInvalidIdsFailValidationBeforeIntentOrCommand(): void
    {
        $store = $this->app->players->store;
        $before = $store->scan(RecordKind::Outbox);
        $transfers = $store->scan(RecordKind::Transfer);
        $reserves = $store->scan(RecordKind::Reserve);
        $receipts = $this->app->unit->connection()->query('SELECT count(*) FROM command_receipts')->fetchColumn();
        $command = $this->envelope($this->ada, 'join', ['seat' => 2]);
        foreach (["\u{00A0}id", "id\u{00A0}", "\u{202F}id", "id\u{202F}", ' trimmed', 'trimmed ', "line\nbreak", str_repeat('Ж', 64).'x', str_repeat('x', 129)] as $id) {
            $payload = ['id' => $id, 'chips' => 1];
            $withdrawal = $this->ada->request('POST', '/withdrawals', $payload);
            self::assertSame(422, $withdrawal->status);
            self::assertArrayHasKey('id', $withdrawal->data['errors']);
            $command['id'] = $id;
            $reply = $this->ada->request('POST', '/commands', $command);
            self::assertSame(422, $reply->status);
            self::assertArrayHasKey('id', $reply->data['errors']);
        }
        self::assertSame($before, $store->scan(RecordKind::Outbox));
        self::assertSame($transfers, $store->scan(RecordKind::Transfer));
        self::assertSame($reserves, $store->scan(RecordKind::Reserve));
        self::assertSame($receipts, $this->app->unit->connection()->query('SELECT count(*) FROM command_receipts')->fetchColumn());
        self::assertSame(3000, $this->ada->request('GET', '/me')->data['balance']['available']);
    }
}
