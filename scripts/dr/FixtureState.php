<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Storage\RecordKind;

final readonly class FixtureState
{
    public Sql $sql;

    public function __construct(public Application $app)
    {
        $this->sql = new Sql($app->unit);
    }

    public function checkpoint(): array
    {
        $tables = $this->sql->rows('SELECT id, status, revision FROM game_tables ORDER BY id');
        $status = array_column($tables, 'status', 'id');
        $paid = $status['table-dr-pending'] === 'waiting';
        check($status === [
            'table-dr-active' => 'running', 'table-dr-paid' => 'waiting',
            'table-dr-paused' => 'paused', 'table-dr-pending' => $paid ? 'waiting' : 'settling',
            'table-dr-waiting' => 'waiting',
        ], 'Unexpected checkpoint lifecycle');
        $jobs = $this->sql->rows('SELECT item_id, match_id, complete FROM settlement_jobs ORDER BY item_id');
        check(array_column($jobs, 'complete', 'item_id') === ['dr-paid' => true, 'dr-pending' => $paid], 'Invalid payout boundary');
        $pending = $jobs[1]['match_id'];
        $wait = $this->app->cards->runtime->store->find('table-dr-waiting');
        check($wait->seat('1001')->reservation->request->expiresAt < time()
            && $wait->seat('1002')->reservation->request->expiresAt > time(), 'Expected exactly one overdue hold');
        $balances = $this->balances();
        check($balances === ($paid ? [[6380, 3600, 0], [6370, 3600, 50]] : [[5190, 4800, 0], [5160, 4800, 50]]),
            'Wrong opening balances or reserves');
        $operations = [MixedFixture::CREDIT, MixedFixture::DEBIT];
        foreach ($operations as $id) {
            check($this->app->players->store->read(RecordKind::Transfer, $id)['status'] === 'pending', 'Expected pending transfer');
        }
        $journal = $this->app->players->store->scan(RecordKind::Journal);
        check(count($journal) === ($paid ? 15 : 14), 'Unexpected opening posting count');

        return ['tables' => $tables, 'operations' => $operations, 'pending' => $pending, 'paid' => $jobs[0]['match_id'],
            'pending_complete' => $paid, 'balances' => $balances, 'journal_count' => count($journal),
            'journal_sha256' => digest($journal), 'active' => $this->snapshot('dr-active'), 'paused' => $this->snapshot('dr-paused'),
            'history_rows' => $this->sql->one('SELECT count(*) AS n FROM player_history')['n']];
    }

    public function balances(): array
    {
        $balances = [];
        foreach (['1001', '1002'] as $id) {
            $value = $this->app->players->funds->balance(new PlayerId($id), new AssetId('CHIP'));
            $balances[] = [$value->available->units, $value->reservedForPlay->units, $value->reservedForWithdrawal->units];
        }

        return $balances;
    }

    public function snapshot(string $item): array
    {
        $table = $this->app->cards->runtime->store->find('table-' . $item);
        $match = $table->match();
        $state = $match->toArray();
        $session = $state['session'];
        $row = $this->sql->one('SELECT checkpoint FROM game_sessions WHERE id = ? AND table_id = ? AND match_id = ?',
            [$match->context->sessionId, $table->id, $match->context->matchId]);
        check(json_decode($row['checkpoint'], true, 64, JSON_THROW_ON_ERROR) === $session, 'Engine snapshot and storage differ');

        return ['match_id' => $match->context->matchId, 'table_revision' => $table->revision(), 'session_revision' => $match->revision(),
            'match_sha256' => digest($state), 'state_sha256' => digest($session['state']), 'rng_sha256' => digest($session['random'])];
    }

    public function awaitCompletion(): void
    {
        $until = hrtime(true) + 90_000_000_000;
        do {
            $result = $this->sql->one(<<<'SQL'
                SELECT (SELECT count(*) FROM settlement_jobs WHERE complete) = 3
                    AND NOT EXISTS (SELECT FROM work_schedule WHERE kind IN ('settlement', 'transfer'))
                    AND NOT EXISTS (SELECT FROM table_seats WHERE table_id = 'table-dr-waiting' AND player_id = '1001')
                    AND NOT EXISTS (SELECT FROM player_records WHERE kind = 'outbox' AND document::json->>'lease_token' IS NOT NULL)
                    AS drained
                SQL);
            if ($result['drained']) {
                return;
            }
            usleep(100000);
        } while (hrtime(true) < $until);
        check(false, 'Worker did not drain the pending effects within 90 seconds');
    }
}
