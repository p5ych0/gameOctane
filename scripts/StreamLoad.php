<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use PDO;
use RuntimeException;

require_once __DIR__ . '/LoadTargets.php';

final class StreamLoad
{
    private array $pending = [];
    private array $capacities = [];
    private array $samples = [];
    private array $commands = [];
    private int $connections = 0;
    private int $oldest = 0;
    private int $failures = 0;
    private int $sessionsBefore = 0;

    public function __construct(private readonly PDO $db)
    {
    }

    public function worker(): void
    {
        $worker = new BackgroundWorker(ProviderMode::Success);
        $polls = $starts = $empty = 0;
        while (!$this->db->query('SELECT stop FROM load_control')->fetchColumn()) {
            ++$polls;
            $count = $worker->poll();
            $starts += $count;
            if ($count === 0) {
                ++$empty;
                $this->db->exec('UPDATE load_control SET empty_at=COALESCE(empty_at,clock_timestamp())');
                sleep(1);
            }
        }
        echo json_encode(compact('polls', 'starts', 'empty') + ['peak_bytes' => memory_get_peak_usage()], JSON_THROW_ON_ERROR);
    }

    public function run(int $parallel, int $cycles, int $intervalMs, bool $arrival = false): array
    {
        $scenario = $this->prepare();
        $processes = [];
        for ($i = 0; $i < $parallel; ++$i) {
            $errors = tempnam(sys_get_temp_dir(), 'load-errors-');
            $proc = proc_open([PHP_BINARY, __DIR__.'/worker-stream.php', 'worker'], [1 => ['pipe', 'w'], 2 => ['file', $errors, 'a']], $pipes);
            $processes[] = [$proc, $pipes[1], $errors];
        }
        $this->waitEmpty();
        $start = microtime(true);
        for ($i = 0; $i < $cycles; ++$i) {
            $this->observeUntil($start + ($i + 1) * $intervalMs / 1000);
            if ($arrival) {
                $this->transfer($scenario, $i);
            } else {
                $this->issue($scenario, $i);
            }
        }
        $timeout = microtime(true) + 60;
        while ($this->pending !== [] && microtime(true) < $timeout) {
            $this->observeUntil(microtime(true) + 0.02);
        }
        $duration = microtime(true) - $start;
        $workers = $this->stop($processes);
        if ($this->pending !== []) {
            throw new RuntimeException('Mixed load left incomplete expected work.');
        }
        $this->verify($scenario, $arrival ? 0 : $cycles);
        return $this->result($parallel, $cycles, $intervalMs, $duration, $workers);
    }

    private function prepare(): Scenario
    {
        (new Isolation($this->db))->reset();
        $this->db->exec('DROP TABLE IF EXISTS load_control; CREATE TABLE load_control(stop boolean,empty_at timestamptz);
            INSERT INTO load_control VALUES(false,NULL)');
        claimMonitor($this->db);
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

    private function waitEmpty(): void
    {
        $deadline = microtime(true) + 30;
        while ($this->db->query('SELECT empty_at FROM load_control')->fetchColumn() === null) {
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
        $s->start($id);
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
        $this->pending[$kind.':'.$id] = ['kind' => $kind, 'id' => $id,
            'committed_at' => (float) $this->db->query('SELECT extract(epoch FROM clock_timestamp())')->fetchColumn()];
    }

    private function observeUntil(float $until): void
    {
        do {
            foreach ($this->pending as $key => $job) {
                if ($this->complete($job)) {
                    $now = (float) $this->db->query('SELECT extract(epoch FROM clock_timestamp())')->fetchColumn();
                    $this->samples[] = $job + ['observed_at' => $now, 'commit_observed_ms' => 1000 * ($now - $job['committed_at'])];
                    unset($this->pending[$key]);
                }
            }
            $this->connections = max($this->connections, (int) $this->db->query('SELECT count(*) FROM pg_stat_activity
                WHERE datname=current_database()')->fetchColumn());
            $this->oldest = max($this->oldest, (int) $this->db->query('SELECT COALESCE(max(work_time()-ready_at),0)
                FROM work_schedule WHERE ready_at<=work_time()')->fetchColumn());
            $this->failures = max($this->failures, (int) $this->db->query('SELECT COALESCE(sum(failures),0) FROM work_schedule')->fetchColumn());
            usleep(5000);
        } while (microtime(true) < $until);
    }

    private function complete(array $job): bool
    {
        $query = match ($job['kind']) {
            'maintenance' => "SELECT document::jsonb->'seats' = '[]'::jsonb
                AND NOT EXISTS(SELECT 1 FROM table_seats WHERE table_id=t.id) FROM game_tables t WHERE t.id=?",
            'settlement' => 'SELECT complete FROM settlement_jobs WHERE match_id=?',
            'transfer' => "SELECT (document::json->>'complete')::boolean FROM player_records WHERE kind='outbox' AND id=?",
        };
        $statement = $this->db->prepare($query);
        $statement->execute([$job['id']]);
        return $statement->fetchColumn() === true;
    }

    private function stop(array $processes): array
    {
        $this->db->exec('UPDATE load_control SET stop=true');
        $reports = [];
        foreach ($processes as [$process, $pipe, $errors]) {
            $text = stream_get_contents($pipe);
            fclose($pipe);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Mixed worker failed.');
            }
            $stderr = file_get_contents($errors);
            unlink($errors);
            $reports[] = json_decode($text, true, 16, JSON_THROW_ON_ERROR) +
                ['stderr' => $stderr, 'logged_failures' => substr_count($stderr, 'Scheduling retry.')];
        }
        return $reports;
    }

    private function verify(Scenario $s, int $cycles): void
    {
        if ($cycles > 0) {
            (new LoadTargets($this->db))->verifyReleased($this->capacities);
        }
        (new LedgerAudit($s->app->players->store))->verify();
        $count = $this->db->query("SELECT count(*) FROM settlement_jobs WHERE complete")->fetchColumn();
        $transfers = $cycles === 0 ? 1 : $cycles;
        $actual = $this->db->query("SELECT operation_id FROM provider_remote WHERE operation_id LIKE 'stream-transfer-%'
            ORDER BY operation_id COLLATE \"C\"")->fetchAll(PDO::FETCH_COLUMN);
        $expected = array_map(static fn (int $i): string => 'stream-transfer-'.$i, range(0, $transfers - 1));
        sort($expected, SORT_STRING);
        $first = $s->balance($s->first);
        $second = $s->balance($s->second);
        if ($actual !== $expected || $first->available->units + $second->available->units !== 400000 + 2 * $transfers
            || $first->total()->units !== $first->available->units || $second->total()->units !== $second->available->units) {
            throw new RuntimeException('Mixed stream provider identities or final financial effects mismatch.');
        }
        if ((int) $count !== $cycles || count($this->samples) !== ($cycles === 0 ? 1 : $cycles * 3)) {
            throw new RuntimeException('Mixed stream composition mismatch.');
        }
    }

    private function result(int $parallel, int $cycles, int $intervalMs, float $duration, array $workers): array
    {
        $claims = $this->db->query('SELECT kind,subject,extract(epoch FROM at_time) AS claim_event_at FROM load_claims')->fetchAll(PDO::FETCH_ASSOC);
        $sql = $this->db->query('SELECT query,calls,total_exec_time FROM pg_stat_statements WHERE dbid=(SELECT oid
            FROM pg_database WHERE datname=current_database()) ORDER BY calls DESC')->fetchAll(PDO::FETCH_ASSOC);
        return compact('parallel', 'cycles', 'intervalMs', 'duration', 'workers', 'claims', 'sql') +
            ['cumulative_connections' => (int) $this->db->query('SELECT sessions FROM pg_stat_database WHERE datname=current_database()')->fetchColumn() - $this->sessionsBefore,
                'empty_poll_at' => $this->db->query('SELECT extract(epoch FROM empty_at) FROM load_control')->fetchColumn(),
                'samples' => $this->samples, 'foreground' => $this->commands, 'peak_observed_connections' => $this->connections,
                'oldest_due_seconds' => $this->oldest, 'max_observed_failures_lower_bound' => $this->failures];
    }
}
