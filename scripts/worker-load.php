<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use PDO;
use RuntimeException;

require getcwd() . '/vendor/autoload.php';
require __DIR__ . '/LoadObservation.php';
require __DIR__ . '/load-monitor.php';

const BURST = 120;

function fixtures(PDO $db, int $size, bool $baseline): int
{
    (new Isolation($db))->reset();
    $then = time() - 180;
    $scenario = new Scenario(new Application($db, new Clock($then)));
    $scenario->seed(0);
    foreach (['idle', 'late'] as $id) {
        $scenario->add($id, fields: ['buyInChips' => 600, 'hands' => 1, 'mode' => 'practice']);
    }
    $scenario->open();
    foreach (['idle', 'late'] as $id) {
        $scenario->act($id, $scenario->second, 'join', ['seat' => 2]);
    }
    $scenario->act('late', $scenario->second, 'disconnect');
    $deadline = $scenario->app->cards->runtime->store->find('table-late')->seat('1002')->disconnectedUntil;
    populate($db, $size, $baseline);
    monitor($db, $baseline);

    return $deadline;
}

function populate(PDO $db, int $size, bool $baseline): void
{
    // The fixture generator also runs against the unmodified benchmark checkout.
    $owner = $baseline ? '' : ',owner_id';
    $db->exec('DROP TABLE IF EXISTS pg_temp.copies');
    $db->exec("CREATE TEMP TABLE copies AS SELECT 'load-' || lpad(n::text, 7, '0') AS item,
        'user-' || n AS actor, CASE WHEN n > " . ($size - BURST) . " THEN 'late' ELSE 'idle' END AS template
        FROM generate_series(1, $size) AS n");
    $db->exec("INSERT INTO player_records(kind,id,document) SELECT 'profile', actor, replace(document,'1002',actor)
        FROM copies CROSS JOIN player_records WHERE kind='profile' AND id='1002'");
    $db->exec("INSERT INTO catalog_records(kind,id,revision,room_id,engine_id,instance_id,document)
        SELECT kind,item,revision,room_id,engine_id,'table-' || item,replace(document, template, item)
        FROM copies JOIN catalog_records ON kind='item' AND id=template");
    $db->exec("INSERT INTO game_tables(id,revision,status,listing,document$owner)
        SELECT 'table-' || item,revision,status,replace(listing::text, template, item)::jsonb,
        replace(replace(replace(document, template, item), participation_id, item),'\"1002\"',to_json(actor)::text)$owner
        FROM copies JOIN game_tables ON id='table-' || template JOIN table_seats ON table_id=id");
    $db->exec("INSERT INTO table_seats(table_id,seat_number,player_id,participation_id)
        SELECT 'table-' || item,2,actor,item FROM copies");
    $db->exec("DELETE FROM table_seats WHERE player_id='1002';
        DELETE FROM catalog_records WHERE kind='item' AND id IN ('idle','late');
        DELETE FROM game_tables WHERE id IN ('table-idle','table-late')");
}

function monitor(PDO $db, bool $baseline): void
{
    $db->exec('CREATE EXTENSION IF NOT EXISTS pg_stat_statements');
    $db->exec('DROP TABLE IF EXISTS load_done');
    $db->exec('CREATE TABLE load_done(id text PRIMARY KEY, at_time timestamptz DEFAULT clock_timestamp())');
    $db->exec(<<<'SQL'
        CREATE OR REPLACE FUNCTION load_end() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            INSERT INTO load_done(id) VALUES (OLD.table_id) ON CONFLICT (id) DO NOTHING;
            RETURN NULL;
        END;
        $$;
        DROP TRIGGER IF EXISTS load_end ON table_seats;
        CREATE TRIGGER load_end AFTER DELETE ON table_seats FOR EACH ROW EXECUTE FUNCTION load_end();
        SQL);
    if (!$baseline) {
        lifecycleMonitor($db, false);
        $db->exec("TRUNCATE work_schedule;
            INSERT INTO work_schedule(kind, subject, ready_at)
            SELECT 'maintenance','table-' || item, floor(extract(epoch FROM now()))::bigint
                + CASE WHEN template='late' THEN 0 ELSE 3600 END FROM copies;
            ANALYZE work_schedule");
    }
    $db->exec('ANALYZE game_tables; ANALYZE catalog_records; ANALYZE table_seats; ANALYZE player_records');
}

function drain(int $max): void
{
    $worker = new BackgroundWorker(ProviderMode::Success);
    $handlers = [];
    for ($pass = 1; $pass <= $max; ++$pass) {
        $count = $worker->poll(static function (string $kind, string $id, float $started, float $returned) use (&$handlers): void {
            $handlers[] = ['kind' => $kind, 'id' => $id, 'started_at' => $started, 'returned_at' => $returned];
        });
        if ($count === 0) {
            break;
        }
        if ($count === null && $pass < $max) {
            sleep(1);
        }
    }
    echo json_encode(['handlers' => $handlers, 'peak' => memory_get_peak_usage(), 'passes' => min($pass, $max)], JSON_THROW_ON_ERROR);
}

function runProcesses(int $parallel, int $limit): array
{
    $processes = [];
    for ($i = 0; $i < $parallel; ++$i) {
        $proc = proc_open([PHP_BINARY, __FILE__, 'drain', (string) $limit], [1 => ['pipe', 'w']], $pipes);
        stream_set_blocking($pipes[1], false);
        $processes[] = [$proc, $pipes[1]];
    }
    $reports = $buffers = [];
    while ($processes !== []) {
        foreach ($processes as $i => [$proc, $pipe]) {
            $buffers[$i] = ($buffers[$i] ?? '') . stream_get_contents($pipe);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $buffers[$i] .= stream_get_contents($pipe);
                fclose($pipe);
                proc_close($proc);
                if ($status['exitcode'] !== 0) {
                    throw new RuntimeException('Worker exited abnormally.');
                }
                $reports[] = json_decode($buffers[$i], true, 8, JSON_THROW_ON_ERROR);
                unset($processes[$i]);
            }
        }
        usleep(5000);
    }

    return $reports;
}

function clearMonitors(PDO $db, bool $baseline): void
{
    $db->exec('DROP TRIGGER IF EXISTS load_end ON table_seats');
    if (!$baseline) {
        $db->exec('DROP TRIGGER IF EXISTS load_lifecycle ON work_schedule');
    }
}

function measure(PDO $db, int $size, int $parallel, int $limit, bool $baseline): array
{
    clearMonitors($db, $baseline);
    $deadline = fixtures($db, $size, $baseline);
    $observer = new LoadObservation($db, $baseline && $limit === 1);
    $db->query('SELECT pg_stat_statements_reset()');
    $sessions = "SELECT sessions FROM pg_stat_database WHERE datname=current_database()";
    $before = $db->query($sessions)->fetchColumn();
    $trace = $baseline ? null : new LoadTrace(BURST);
    $start = $db->query('SELECT clock_timestamp()::text')->fetchColumn();
    $workers = runProcesses($parallel, $limit);
    $trace?->collect();
    $observer->sample();
    if ($baseline && $limit === 1 && $db->query('SELECT count(*) FROM load_done')->fetchColumn() === 0) {
        $observer->verifyUnchanged();
    } else {
        $observer->verify();
    }
    $expected = $observer->expectedIds();
    $jobs = array_map(static fn (string $id): array => ['kind' => 'maintenance', 'id' => $id], $expected);
    $origin = $db->prepare('SELECT extract(epoch FROM ?::timestamptz)');
    $origin->execute([$start]);
    $observation = $baseline ? [] : $trace->verify($db, $workers, $jobs, (float) $origin->fetchColumn()) + ['expected_ids' => $expected];
    $latencies = $db->prepare('SELECT extract(epoch FROM (at_time - ?::timestamptz))*1000 FROM load_done ORDER BY at_time');
    $latencies->execute([$start]);
    $ms = array_map('floatval', $latencies->fetchAll(PDO::FETCH_COLUMN));
    $maxLateMs = $ms === [] ? null : (float) $db->query("SELECT 1000 * (extract(epoch FROM max(at_time)) - $deadline) FROM load_done")->fetchColumn();
    $queries = (int) $db->query('SELECT sum(calls) FROM pg_stat_statements WHERE dbid=(SELECT oid FROM pg_database
        WHERE datname=current_database())')->fetchColumn();
    $connections = $db->query($sessions)->fetchColumn() - $before;
    if ($limit > 1 && count($ms) !== BURST) {
        throw new RuntimeException('Incomplete burst of ' . count($ms));
    }

    return compact('size', 'parallel', 'limit', 'workers', 'queries', 'connections', 'maxLateMs', 'ms', 'observation');
}

if (($argv[1] ?? null) === 'drain') {
    drain((int) $argv[2]);
    exit;
}
if (count(['expected']) !== count(['wrong'])) {
    throw new RuntimeException('Invalid equal-count negative control.');
}
try {
    LoadObservation::requireComposition(['expected'], ['wrong']);
    throw new RuntimeException('Negative composition control was accepted.');
} catch (RuntimeException $failure) {
    if (!str_starts_with($failure->getMessage(), 'Completed identifiers')) {
        throw $failure;
    }
}
fwrite(STDERR, "Equal-count wrong-composition control: legacy count accepts; exact verifier rejects.\n");
$db = (new Connection())->open();
(new Isolation($db))->requireCurrent();
if (($argv[1] ?? null) === 'baseline') {
    foreach ([1000, 10000, 100000] as $size) {
        $limit = $size === 100000 ? 1 : intdiv($size, 50);
        echo json_encode(measure($db, $size, 1, $limit, true), JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    exit;
}
$orders = [[1, 2, 4, 8], [8, 4, 2, 1], [2, 8, 1, 4]];
foreach ($orders as $repeat => $order) {
    foreach ([1000, 10000, 100000] as $size) {
        foreach ($order as $parallel) {
            echo json_encode(['repeat' => $repeat] + measure($db, $size, $parallel, BURST, false), JSON_THROW_ON_ERROR) . PHP_EOL;
        }
    }
}
