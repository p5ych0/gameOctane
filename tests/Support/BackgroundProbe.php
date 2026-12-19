<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use P5ych0\CardGames\Table\Table;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** Exercise the independently scheduled service with the same database as RestartProbe. */
final readonly class BackgroundProbe
{
    private const string TRANSFER = 'ЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖЖ';
    private const string CURSOR = 'storage/statement-cursor.json';
    private HttpClient $owner;
    private Application $app;

    public function __construct()
    {
        $this->owner = new HttpClient(getenv('ADA_TOKEN'), 'http://peer:8000');
        $this->app = new Application((new Connection())->open());
    }

    public function prepare(): void
    {
        $scenario = new Scenario($this->app);
        $scenario->start('holdem-two');
        $end = (new GameRequests($this->owner))->act('act', ['action' => 'fold', 'arguments' => []], 'holdem-two');
        $match = $end->data['engine']['data']['match_id'];
        Assert::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $finished = $this->app->cards->runtime->store->find('table-holdem-two')->settlement()->completedAt;
        // Place the first page boundary strictly after game completion.
        $this->await(static fn (): bool => time() > $finished, 5);
        $withdrawal = $this->owner->request('POST', '/withdrawals', ['id' => 'before-payment', 'chips' => 100]);
        Assert::assertSame('succeeded', $withdrawal->data['status']);
        $page = $this->owner->request('GET', '/history/1001/balance?limit=4')->data;
        Assert::assertSame(['top-up-succeeded', 'reserve', 'reserve', 'withdrawal-hold'], array_column($page['items'], 'type'));
        Assert::assertGreaterThan($finished, $page['next']['timestamp']);
        $cursor = ['afterTime' => $page['next']['timestamp'], 'afterSequence' => $page['next']['sequence']];
        file_put_contents(self::CURSOR, json_encode([$cursor, $match, $finished], JSON_THROW_ON_ERROR));

        $scenario->withdraw($scenario->second, 10, self::TRANSFER);
        // An isolated malformed job must not prevent the real jobs from completing.
        $this->app->unit->connection()->exec("INSERT INTO work_schedule(kind,subject,ready_at) VALUES ('maintenance','absent-table',0)");
        $this->invite('1002', 'BOHDAN_TOKEN', 2, 600);
        $this->invite('1003', 'SPECTATOR_TOKEN', 3, 8);
        $this->roomCommand('revoke', ['id' => 'grant-1002']);
        Assert::assertCount(2, $this->app->cards->runtime->store->find('table-preferans')->seats());
        echo "Queued settlement, withdrawal and two private seats before HTTP restart.\n";
    }

    public function verifyFirstPass(): void
    {
        $this->await(fn (): bool => $this->app->cards->runtime->jobs->pending() === []
            && $this->app->cards->runtime->store->find('table-preferans')->seats() === []
            && $this->outbox()['attempts'] === 1 && $this->outbox()['lease_until'] === 0, 25);
        Assert::assertFalse($this->outbox()['complete']);
        $removed = $this->app->unit->connection()->exec("DELETE FROM work_schedule WHERE subject='absent-table' AND failures BETWEEN 1 AND 5");
        Assert::assertSame(1, $removed);
        $remote = $this->app->players->provider->status(new OperationId(self::TRANSFER));
        Assert::assertSame(TransferStatus::Succeeded, $remote->status);
        Assert::assertSame(128, strlen(self::TRANSFER));
        Assert::assertSame(self::TRANSFER, $remote->providerRef);
        Assert::assertCount(1, $this->workers());
        Assert::assertSame([], $this->owner->request('GET', '/items/preferans')->data['engine']['data']['seats']);
        $this->verifyStatement();
        $this->app->players->profiles->changeStatus(new PlayerId('1002'), ProfileStatus::Blocked);
        $this->await(fn (): bool => $this->activeTable()->seat('1002')->disconnectedUntil !== null, 10);
        Assert::assertSame('running', $this->activeTable()->status()->value);
        echo "Automatic cleanup, settlement, statement continuation and system disconnect passed.\n";
    }

    public function verifyRecovery(): void
    {
        $this->await(fn (): bool => $this->outbox()['complete'], 50);
        Assert::assertSame(2, $this->outbox()['attempts']);
        Assert::assertCount(2, $this->workers());
        $this->verifyStatement();
        $this->verifyExpiredReservation();
        $this->await(fn (): bool => $this->activeTable()->status()->value === 'paused', 130);
        Assert::assertSame([], $this->app->cards->runtime->jobs->pending());
        $this->app->players->profiles->changeStatus(new PlayerId('1002'), ProfileStatus::Active);
        $guest = new HttpClient(getenv('BOHDAN_TOKEN'));
        $balance = $guest->request('GET', '/me')->data['balance'];
        Assert::assertSame(1790, $balance['available']);
        Assert::assertSame(1200, $balance['reserved_play']);
        Assert::assertSame(0, $balance['reserved_withdrawal']);
        $match = $this->activeTable()->match()->context->matchId;
        $resume = (new GameRequests($guest))->act('reconnect');
        Assert::assertSame($match, $resume->data['engine']['data']['match_id']);
        Assert::assertSame('running', $resume->data['engine']['data']['status']);
        (new LedgerAudit($this->app->players->store))->verify();
        $report = ['workers' => $this->workers(), 'expired_and_revoked_seats_released' => true, 'settlement_after_restart' => true,
            'statement_continued' => true, 'provider_attempts' => $this->outbox()['attempts'],
            'expired_reservation_released' => true, 'system_disconnect' => true, 'timeout_pause' => true, 'same_match_resumed' => true];
        file_put_contents('reports/background.json', json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        echo "Restarted worker reconciled the provider and paused the active match. Reconnect passed.\n";
    }

    private function verifyExpiredReservation(): void
    {
        // Submit a real join with an earlier clock. Only the worker can expire it.
        $past = new Application((new Connection())->open(), new Clock(time() - 601));
        $scenario = new Scenario($past);
        $joined = $scenario->act('holdem-two', $scenario->first, 'join', ['seat' => 2], 'expired-waiting-hold');
        Assert::assertCount(1, $joined['engine']['data']['seats']);
        $this->await(fn (): bool => $this->app->cards->runtime->store->find('table-holdem-two')->seats() === [], 10);
        $rows = $this->owner->request('GET', '/history/1001/balance')->data['items'];
        $tail = array_slice($rows, -3);
        Assert::assertSame(['settlement', 'reserve', 'expire'], array_column($tail, 'type'));
        Assert::assertLessThan($tail[0]['timestamp'], $tail[1]['timestamp']);
        Assert::assertGreaterThan($tail[0]['sequence'], $tail[1]['sequence']);
        Assert::assertSame($tail[0]['balance'], $tail[2]['balance']);
        Assert::assertSame($tail[2]['balance'], $this->owner->request('GET', '/me')->data['balance']);
    }

    private function verifyStatement(): void
    {
        [$cursor, $match, $finished] = json_decode(file_get_contents(self::CURSOR), true, 8, JSON_THROW_ON_ERROR);
        $client = new HttpClient(getenv('ADA_TOKEN'));
        $page = $client->request('GET', '/history/1001/balance?' . http_build_query($cursor))->data;
        Assert::assertNull($page['next']);
        Assert::assertSame(['withdrawal-succeeded', 'settlement'], array_column($page['items'], 'type'));
        $last = $page['items'][1];
        Assert::assertSame($match, $last['match_id']);
        Assert::assertGreaterThan($finished, $last['timestamp']);
        Assert::assertGreaterThan($page['items'][0]['sequence'], $last['sequence']);
        Assert::assertSame(1590, $last['balance']['available']);
        Assert::assertSame(1200, $last['balance']['reserved_play']);
        Assert::assertSame($this->owner->request('GET', '/me')->data['balance'], $last['balance']);
        $games = $client->request('GET', '/history/1001/games?match=' . rawurlencode($match))->data;
        Assert::assertCount(1, $games['items']);
        Assert::assertSame(gmdate('Y-m-d\TH:i:s\Z', $finished), $games['items'][0]['finished_utc']);
    }

    private function invite(string $id, string $tokenName, int $seat, int $duration): void
    {
        $this->roomCommand('invite', ['id' => 'grant-' . $id, 'playerId' => $id, 'expiresAt' => time() + $duration]);
        $guest = new GameRequests(new HttpClient(getenv($tokenName)));
        $guest->act('join', ['seat' => $seat], 'preferans');
    }

    private function roomCommand(string $kind, array $arguments): void
    {
        $revision = $this->owner->request('GET', '/rooms/friends')->data['revision'];
        $result = $this->owner->request('POST', '/commands', [
            'id' => $kind . '-' . $arguments['id'], 'kind' => $kind, 'target' => 'friends',
            'roomRevision' => $revision, 'arguments' => $arguments,
        ]);
        Assert::assertSame(200, $result->status);
    }

    private function workers(): array
    {
        return array_values(array_unique(file('reports/background-workers.txt', FILE_IGNORE_NEW_LINES)));
    }

    private function outbox(): array
    {
        return $this->app->players->store->read(RecordKind::Outbox, self::TRANSFER);
    }

    private function activeTable(): Table
    {
        return $this->app->cards->runtime->store->find('table-holdem-one');
    }

    private function await(callable $ready, int $seconds): void
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        do {
            if ($ready()) {
                return;
            }
            usleep(250000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('The automatic background operation did not complete before its deadline.');
    }
}
