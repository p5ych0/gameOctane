<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GameIntegration\Storage\RestoredTransferAudit;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use PDO;
use Pdo\Pgsql;
use RuntimeException;

require_once __DIR__ . '/LoadTargets.php';

final class StreamLoad
{
    private array $expected = [];
    private array $capacities = [];
    private array $commands = [];
    private int $sessionsBefore = 0;

    public function __construct(private readonly PDO $db)
    {
    }

    public function worker(string $mode): void
    {
        $worker = new BackgroundWorker(ProviderMode::Success);
        $handlers = [];
        if ($mode !== 'sleep') {
            if (!$this->db instanceof Pgsql) {
                throw new RuntimeException('The notification experiment requires the PostgreSQL driver.');
            }
            $this->db->exec('LISTEN load_due');
        }
        $polls = $starts = $empty = $notifications = 0;
        while (!$this->db->query('SELECT stop FROM load_control')->fetchColumn()) {
            ++$polls;
            $count = $worker->poll(static function (string $kind, string $id, float $started, float $returned) use (&$handlers): void {
                $handlers[] = ['kind' => $kind, 'id' => $id, 'started_at' => $started, 'returned_at' => $returned];
            });
            $starts += $count;
            if ($count === 0) {
                ++$empty;
                if ($empty === 1) {
                    $this->db->exec('UPDATE load_control SET ready=ready+1, empty_at=clock_timestamp()');
                }
                if ($mode !== 'sleep') {
                    $notifications += (int) ($this->db->getNotify(PDO::FETCH_ASSOC, 1000) !== false);
                } else {
                    sleep(1);
                }
            }
        }
        echo json_encode(compact('polls', 'starts', 'empty', 'handlers', 'notifications') + ['peak_bytes' => memory_get_peak_usage()], JSON_THROW_ON_ERROR);
    }

    public function run(int $parallel, int $cycles, int $intervalMs, bool $arrival = false, string $mode = 'sleep'): array
    {
        $scenario = $this->prepare();
        lifecycleMonitor($this->db, $mode === 'notify');
        $trace = new LoadTrace($arrival ? 1 : 3 * $cycles, true);
        $processes = [];
        try {
            for ($i = 0; $i < $parallel; ++$i) {
                $errors = tempnam(sys_get_temp_dir(), 'load-errors-');
                $proc = proc_open([PHP_BINARY, __DIR__.'/worker-stream.php', 'worker', $mode], [1 => ['pipe', 'w'], 2 => ['file', $errors, 'a']], $pipes);
                $processes[] = [$proc, $pipes[1], $errors];
            }
            $this->waitEmpty($parallel);
            $duration = $this->produce($trace, $scenario, $cycles, $intervalMs, $arrival);
        } finally {
            $workers = $this->stop($processes);
        }
        $observed = $trace->verify($this->db, $workers, $this->expected);
        $effects = $this->verify($scenario, $arrival ? 0 : $cycles);

        return compact('mode', 'effects') + $observed + $this->result($parallel, $cycles, $intervalMs, $duration, $workers);
    }

    private function produce(LoadTrace $trace, Scenario $scenario, int $cycles, int $intervalMs, bool $arrival): float
    {
        $start = microtime(true);
        for ($i = 0; $i < $cycles; ++$i) {
            $delay = $start + ($i + 1) * $intervalMs / 1000 - microtime(true);
            if ($delay > 0) {
                usleep((int) ($delay * 1_000_000));
            }
            if ($arrival) {
                $this->transfer($scenario, $i);
            } else {
                $this->issue($scenario, $i);
            }
        }
        $trace->collect();

        return microtime(true) - $start;
    }

    private function prepare(): Scenario
    {
        (new Isolation($this->db))->reset();
        $this->db->exec('CREATE EXTENSION IF NOT EXISTS pg_stat_statements');
        $this->db->exec('DROP TRIGGER IF EXISTS load_end ON table_seats;
            DROP TRIGGER IF EXISTS load_lifecycle ON work_schedule;
            DROP TABLE IF EXISTS load_control; CREATE TABLE load_control(stop boolean,empty_at timestamptz,ready int);
            INSERT INTO load_control VALUES(false,NULL,0)');
        $s = new Scenario(new Application($this->db));
        $s->seed(100000);
        $actor = $s->app->players->access->current($s->first);
        $room = $s->app->lobby->views->room(new RoomId('mixed'), $actor);
        $policy = $room->policy->toArray();
        $policy['quota']['max'] = 1000;
        $policy['engines']['cards']['quota']['max'] = 1000;
        $s->app->lobby->rooms->configure($room->id, $room->revision, $actor, RoomPolicy::fromArray($policy));
        $s->add('initial', fields: ['buyInChips' => 600, 'mode' => 'practice', 'hands' => 1]);
        $s->open();
        $this->db->query('SELECT pg_stat_statements_reset()');
        $this->sessionsBefore = (int) $this->db->query('SELECT sessions FROM pg_stat_database WHERE datname=current_database()')->fetchColumn();
        return $s;
    }

    private function waitEmpty(int $parallel): void
    {
        $deadline = microtime(true) + 30;
        while ($this->db->query('SELECT ready FROM load_control')->fetchColumn() !== $parallel) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Worker did not reach an empty poll.');
            }
            usleep(5000);
        }
    }

    private function issue(Scenario $s, int $i): void
    {
        $begin = microtime(true);
        $id = 'stream-'.$i;
        $s->add($id);
        $started = $s->start($id);
        $this->capacities['table-' . $id] = max($started['engine']['data']['config']['allowed_players']);
        $s->act($id, $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $ended = $s->act($id, $s->second, 'act', ['action' => 'fold', 'arguments' => []]);
        $this->enqueue('settlement', $ended['engine']['data']['match_id']);
        $this->transfer($s, $i);
        $late = new Scenario(new Application($this->db, new Clock(time() - 180)));
        $late->add('late-'.$i, fields: ['buyInChips' => 600, 'mode' => 'practice', 'hands' => 1]);
        $joined = $late->act('late-'.$i, $late->second, 'join', ['seat' => 2]);
        $this->capacities['table-late-'.$i] = max($joined['engine']['data']['config']['allowed_players']);
        $late->act('late-'.$i, $late->second, 'disconnect');
        $this->enqueue('maintenance', 'table-late-'.$i);
        $this->commands[] = ['cycle' => $i, 'foreground_ms' => 1000 * (microtime(true) - $begin)];
    }

    private function transfer(Scenario $s, int $i): void
    {
        $request = new TransferRequest(new OperationId('stream-transfer-'.$i), $s->first->player,
            new Amount($s->balance($s->first)->available->asset, 2), $s->app->players->provider->id());
        $s->app->players->funds->topUp($request, $s->app->players->provider);
        $this->enqueue('transfer', $request->id->value);
    }

    private function enqueue(string $kind, string $id): void
    {
        $this->expected[] = compact('kind', 'id');
    }

    private function stop(array $processes): array
    {
        $this->db->exec('UPDATE load_control SET stop=true');
        $outputs = [];
        foreach ($processes as [$process, $pipe, $errors]) {
            $text = stream_get_contents($pipe);
            fclose($pipe);
            $outputs[] = [$text, proc_close($process), file_get_contents($errors)];
            unlink($errors);
        }
        $reports = [];
        foreach ($outputs as [$text, $exit, $stderr]) {
            if ($exit !== 0 || $stderr !== '') {
                throw new RuntimeException('Mixed worker failed or reported unexpected diagnostics.');
            }
            $reports[] = json_decode($text, true, 16, JSON_THROW_ON_ERROR) +
                ['stderr' => $stderr, 'logged_failures' => substr_count($stderr, 'Scheduling retry.')];
        }

        return $reports;
    }

    private function verify(Scenario $s, int $cycles): array
    {
        if ($cycles > 0) {
            (new LoadTargets($this->db))->verifyReleased($this->capacities);
        }
        (new RestoredTransferAudit($s->app->unit))->verify();
        (new LedgerAudit($s->app->players->store))->verify();
        $count = $this->db->query("SELECT count(*) FROM settlement_jobs WHERE complete")->fetchColumn();
        $transfers = $cycles === 0 ? 1 : $cycles;
        $actual = $this->db->query("SELECT operation_id FROM provider_remote WHERE operation_id LIKE 'stream-transfer-%'
            ORDER BY operation_id COLLATE \"C\"")->fetchAll(PDO::FETCH_COLUMN);
        $expected = array_map(static fn (int $i): string => 'stream-transfer-'.$i, range(0, $transfers - 1));
        sort($expected, SORT_STRING);
        $this->checkPostings($expected);
        $first = $s->balance($s->first);
        $second = $s->balance($s->second);
        if ($actual !== $expected || $first->available->units !== 200000 + 20 * $cycles + 2 * $transfers
            || $second->available->units !== 200000 - 20 * $cycles
            || $first->total()->units !== $first->available->units || $second->total()->units !== $second->available->units) {
            throw new RuntimeException('Mixed stream provider identities or final financial effects mismatch.');
        }
        if ((int) $count !== $cycles || count($this->expected) !== ($cycles === 0 ? 1 : $cycles * 3)) {
            throw new RuntimeException('Mixed stream composition mismatch.');
        }
        $waiting = $this->db->query("SELECT count(*) FROM game_tables t WHERE t.status='waiting'
            AND t.document::json->>'status'='waiting' AND " . LoadTargets::RELEASED)->fetchColumn();
        if ($waiting !== 1 + 2 * $cycles || !$this->db->query("SELECT EXISTS(SELECT 1 FROM game_tables WHERE id='table-initial')")->fetchColumn()
            || $this->db->query('SELECT count(*) FROM work_schedule')->fetchColumn() !== 0) {
            throw new RuntimeException('Unexpected final table state or remaining scheduled work.');
        }

        return ['balances' => [$first->available->units, $second->available->units], 'provider_ids' => $actual,
            'waiting' => $waiting, 'settlements' => $count];
    }

    private function checkPostings(array $expected): void
    {
        $rows = $this->db->query("SELECT op.id FROM player_records op
            JOIN player_records j ON j.kind='journal' AND j.id=op.document::json #>> '{ledger_entries,0}'
            JOIN player_records o ON o.kind='outbox' AND o.id=op.id
            JOIN provider_remote p ON p.operation_id=op.id
            WHERE op.kind='transfer' AND op.id LIKE 'stream-transfer-%' AND op.state='succeeded'
                AND p.result::json->>'status'='succeeded' AND p.result::jsonb->'request'=op.document::jsonb->'request'
                AND op.document::json #>> '{request,player_id}'='1001' AND op.document::json #>> '{request,amount,units}'='2'
                AND o.document::json->>'attempts'='1' AND json_array_length(op.document::json->'ledger_entries')=1
                AND j.document::json #>> '{entry,correlations,operation_id}'=op.id
                AND j.document::json #>> '{entry,type}'='top-up-succeeded'
                AND j.document::json #>> '{entry,lines,1,player_id}'='1001'
                AND j.document::json #>> '{entry,lines,1,delta}'='2' ORDER BY op.id COLLATE \"C\"");
        LoadObservation::requireComposition($expected, $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    private function result(int $parallel, int $cycles, int $intervalMs, float $duration, array $workers): array
    {
        $sql = $this->db->query('SELECT query,calls,total_exec_time FROM pg_stat_statements WHERE dbid=(SELECT oid
            FROM pg_database WHERE datname=current_database()) ORDER BY calls DESC')->fetchAll(PDO::FETCH_ASSOC);
        return compact('parallel', 'cycles', 'intervalMs', 'duration', 'workers', 'sql') +
            ['cumulative_connections' => (int) $this->db->query('SELECT sessions FROM pg_stat_database WHERE datname=current_database()')->fetchColumn() - $this->sessionsBefore,
                'empty_poll_at' => $this->db->query('SELECT extract(epoch FROM empty_at) FROM load_control')->fetchColumn(),
                'foreground' => $this->commands];
    }
}
