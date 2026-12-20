<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use DomainException;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use PDO;
use RuntimeException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/gameLobby/integration/tests/Support/DatabaseDigest.php';

function snapshot(PDO $db): array
{
    $hashes = (new DatabaseDigest($db))->all();
    $counts = [];
    foreach (array_keys($hashes) as $table) {
        $counts[$table] = $db->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
    $sequence = $db->query("SELECT s.*, p.seqtypid, p.seqstart, p.seqincrement, p.seqmax, p.seqmin, p.seqcache, p.seqcycle
        FROM history_sequence s JOIN pg_sequence p ON p.seqrelid = 'history_sequence'::regclass")->fetch(PDO::FETCH_ASSOC);

    return compact('hashes', 'counts', 'sequence');
}

function audit(PgUnit $unit): array
{
    $durations = [];
    $failure = null;
    foreach ((new RestoredDatabaseAudit($unit))->stages() as $phase => $check) {
        $start = hrtime(true);
        try {
            $check->verify();
        } catch (DomainException $exception) {
            $failure = $phase;
            break;
        } finally {
            $durations[$phase] = (hrtime(true) - $start) / 1000000;
            if ($unit->active() || $unit->connection()->inTransaction()) {
                throw new RuntimeException('Audit left a transaction open.');
            }
        }
    }

    return compact('durations', 'failure');
}

$db = (new Connection())->open();
$unit = new PgUnit($db);
echo json_encode($argv[1] === 'snapshot' ? snapshot($db) : audit($unit), JSON_THROW_ON_ERROR) . PHP_EOL;
