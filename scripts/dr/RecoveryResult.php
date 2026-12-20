<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GamePlayer\Storage\RecordKind;

final readonly class RecoveryResult
{
    private Sql $sql;

    public function __construct(private FixtureState $state, private RecoveryHttp $http, private array $before)
    {
        $this->sql = $state->sql;
    }

    public function verify(): array
    {
        $this->state->awaitCompletion();
        $balances = $this->state->balances();
        // Both started with 10,000 units. Two small-blind losses offset one big-blind gain.
        check($balances === [[8870, 1200, 0], [7550, 2400, 0]], 'Unexpected final balances or reserves');
        check($this->state->snapshot('dr-paused') === $this->before['paused'], 'Paused match changed during recovery');
        $journal = $this->state->app->players->store->scan(RecordKind::Journal);
        check(count($journal) === 19, 'Unexpected journal size');
        $owners = [];
        foreach (['1001', '1002'] as $index => $owner) {
            $history = $this->http->histories($owner, $balances[$index]);
            $owners[$owner] = [
                'net_units' => $this->games($owner, $history['games']),
                'movements' => $this->movements($owner, $history['balance'], $journal),
            ];
        }
        [$settlements, $payout] = $this->settlements($journal);
        $result = ['balances' => $balances, 'tables' => $this->http->tables(), 'reserves' => $this->reserves(),
            'settlements' => $settlements, 'payout_check' => $payout, 'journal' => count($journal), 'owners' => $owners,
            'provider_effects' => $this->effects($journal), 'maintenance' => $this->maintenance()];
        $before = $this->businessDigest();
        $this->http->replay();
        check($before === $this->businessDigest(), 'Replaying a command changed committed records');

        return $result + ['command_replayed' => true, 'withdrawal_replayed' => true, 'unchanged_on_replay' => true];
    }

    private function games(string $owner, array $games): array
    {
        $expected = ['dr-active' => $this->before['active']['match_id'], 'dr-paid' => $this->before['paid'],
            'dr-paused' => $this->before['paused']['match_id'], 'dr-pending' => $this->before['pending']];
        $net = [];
        foreach ($games as $game) {
            $item = $game['item_id'];
            check(isset($expected[$item]) && $expected[$item] === $game['match_id'], 'Missing or repeated match');
            unset($expected[$item]);
            $paused = $item === 'dr-paused';
            check($game['type'] === ($paused ? 'started' : 'completed') && $game['buy_in']['units'] === 1200,
                'Game status or buy-in differs');
            $net[$item] = $game['net_units'];
            check($paused ? $game['returned'] === null : $game['returned']['units'] === 1200 + $net[$item],
                'Unexpected game return');
        }
        ksort($net);
        $sign = $owner === '1001' ? 1 : -1;
        check($net === ['dr-active' => 20 * $sign, 'dr-paid' => -10 * $sign, 'dr-paused' => null, 'dr-pending' => -10 * $sign],
            'A result did not match the played blinds');

        return $net;
    }

    private function movements(string $owner, array $rows, array $journal): array
    {
        $expected = [];
        foreach ($journal as $id => $record) {
            if (isset($record['changes'][$owner])) {
                $expected[$id] = $record;
            }
        }
        $previous = 0;
        foreach ($rows as $row) {
            $id = $row['entry_id'];
            $source = $expected[$id] ?? null;
            check($source !== null && $row['sequence'] === $source['sequence'] && $row['sequence'] > $previous
                && $row['type'] === $source['entry']['type'] && $row['timestamp'] === $source['entry']['timestamp'],
                'Missing, repeated or misordered movement');
            foreach (['deltas', 'balance', 'amount'] as $field) {
                check($row[$field] === $source['changes'][$owner][$field], 'Statement differs from owner journal');
            }
            $previous = $row['sequence'];
            unset($expected[$id]);
        }
        check($expected === [] && count($rows) === 11, 'Incomplete owner statement');
        $counts = array_count_values(array_column($rows, 'type'));
        ksort($counts);

        return $counts;
    }

    private function reserves(): array
    {
        $records = $this->state->app->players->store->scan(RecordKind::Reserve);
        $counts = array_count_values(array_column($records, 'state'));
        ksort($counts);
        check($counts === ['active' => 2, 'expired' => 1, 'held' => 1, 'settled' => 6], 'Unexpected reservation totals');
        foreach ($records as $record) {
            $request = $record['request'];
            if ($request['engine']['instance_id'] === 'table-dr-waiting') {
                check($record['state'] === ($request['player_id'] === '1001' ? 'expired' : 'held'), 'Wrong hold expired');
            }
        }
        $seats = $this->sql->rows("SELECT player_id FROM table_seats WHERE table_id = 'table-dr-waiting'");
        check(array_column($seats, 'player_id') === ['1002'], 'Expired waiting seat still occupied');

        return $counts;
    }

    private function settlements(array $journal): array
    {
        $expected = [$this->before['active']['match_id'], $this->before['pending'], $this->before['paid']];
        sort($expected);
        $jobs = $this->sql->rows('SELECT match_id, complete FROM settlement_jobs ORDER BY match_id');
        check(array_column($jobs, 'match_id') === $expected && array_column($jobs, 'complete') === [true, true, true],
            'Unexpected settlement jobs');
        $paid = [];
        foreach ($journal as $record) {
            if ($record['entry']['type'] === 'settlement') {
                $paid[] = $record['entry']['correlations']['match_id'];
            }
        }
        sort($paid);
        $receipts = $this->sql->rows("SELECT match_id FROM player_records WHERE kind = 'settlement' ORDER BY match_id");
        check($paid === $expected && array_column($receipts, 'match_id') === $expected, 'Expected one posting and receipt per match');

        $target = $this->before['pending'];

        return [count($paid), [
            'match_id' => $target,
            'postings' => array_count_values($paid)[$target],
            'jobs' => array_count_values(array_column($jobs, 'match_id'))[$target],
            'receipts' => array_count_values(array_column($receipts, 'match_id'))[$target],
        ]];
    }

    private function effects(array $journal): array
    {
        $effects = [];
        foreach ([MixedFixture::CREDIT, MixedFixture::DEBIT] as $id) {
            $credit = $id === MixedFixture::CREDIT;
            $transfer = $this->state->app->players->store->read(RecordKind::Transfer, $id);
            $remote = $this->sql->rows('SELECT result FROM provider_remote WHERE operation_id = ?', [$id]);
            check(count($remote) === 1, 'Expected one durable remote effect per operation');
            $result = json_decode($remote[0]['result'], true, 64, JSON_THROW_ON_ERROR);
            check($transfer['request']['operation_id'] === $id && $transfer['status'] === 'succeeded'
                && $transfer['provider_ref'] === $id && $result['reference'] === $id && $result['status'] === 'succeeded'
                && $result['request'] === $transfer['request'] && $result['direction'] === $transfer['direction']
                && $transfer['direction'] === ($credit ? 'top-up' : 'withdrawal')
                && $transfer['request']['player_id'] === ($credit ? '1001' : '1002')
                && $transfer['request']['amount']['units'] === ($credit ? MixedFixture::CREDIT_UNITS : MixedFixture::DEBIT_UNITS),
                'Provider and local receipt disagree');
            $types = [];
            foreach ($journal as $entryId => $record) {
                if (($record['entry']['correlations']['operation_id'] ?? null) === $id) {
                    check(in_array($entryId, $transfer['ledger_entries'], true), 'Unlinked transfer movement');
                    $types[] = $record['entry']['type'];
                }
            }
            sort($types);
            check($types === ($credit ? ['top-up-succeeded'] : ['withdrawal-hold', 'withdrawal-succeeded'])
                && count($transfer['ledger_entries']) === count($types), 'Missing or duplicated transfer movement');
            $effects[$id] = count($remote);
        }

        return $effects;
    }

    private function maintenance(): array
    {
        $until = hrtime(true) + 5_000_000_000;
        do {
            $rows = $this->sql->rows("SELECT subject FROM work_schedule WHERE kind = 'maintenance'
                AND failures = 0 AND lease IS NULL AND ready_at > work_time() ORDER BY subject");
            $subjects = array_column($rows, 'subject');
            if ($subjects === ['table-dr-paused', 'table-dr-waiting']) {
                check($this->sql->one('SELECT count(*) AS n FROM work_schedule')['n'] === 2, 'Unexpected remaining work');

                return $subjects;
            }
            usleep(100000);
        } while (hrtime(true) < $until);
        throw new FixtureFailure('Maintenance still not rescheduled after five seconds');
    }

    /** Ignore periodic maintenance leases. A replay must leave all financial rows and command receipts untouched. */
    private function businessDigest(): array
    {
        $hashes = [];
        foreach (['player_records', 'player_history', 'settlement_jobs', 'game_tables', 'game_sessions',
            'table_seats', 'provider_remote', 'command_receipts'] as $table) {
            $hashes[$table] = digest($this->sql->rows("SELECT row_to_json(t)::text AS row FROM $table t ORDER BY 1"));
        }
        $hashes['allocator'] = $this->sql->one('SELECT last_value, is_called FROM history_sequence');

        return $hashes;
    }
}
