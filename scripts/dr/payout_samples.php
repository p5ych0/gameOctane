<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;
use PDO;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$db = (new Connection())->open();
(new Isolation($db))->requireCurrent();
// Exercise the exact query against isolated rows, including one distractor for each filter.
$samples = <<<'SQL'
    WITH seed(id) AS (VALUES ('match-' || repeat('0', 32))),
    entries(kind, event, engine, instance, match) AS (
        SELECT 'journal', 'settlement', 'cards', 'table-dr-pending', id
        FROM seed, generate_series(1, CAST(:copies AS integer))
        UNION ALL SELECT 'journal', 'settlement', 'cards', 'table-dr-pending', 'other'
        UNION ALL SELECT 'journal', 'settlement', 'other', 'table-dr-pending', id FROM seed
        UNION ALL SELECT 'journal', 'settlement', 'cards', 'other', id FROM seed
        UNION ALL SELECT 'journal', 'release', 'cards', 'table-dr-pending', id FROM seed
        UNION ALL SELECT 'other', 'settlement', 'cards', 'table-dr-pending', id FROM seed
    ),
    player_records(kind, document, engine_id, instance_id, match_id) AS (
        SELECT kind, json_build_object('entry', json_build_object('type', event, 'correlations',
            json_build_object('engine_id', engine, 'instance_id', instance, 'match_id', match)))::text,
            NULL, NULL, NULL FROM entries
        UNION ALL SELECT 'settlement', '{}', 'cards', 'table-dr-pending', id FROM seed
        UNION ALL SELECT 'settlement', '{}', 'cards', 'table-dr-pending', 'other'
    ),
    settlement_jobs(item_id, table_id, match_id, complete) AS (
        SELECT 'dr-pending', 'table-dr-pending', id, true FROM seed
        UNION ALL SELECT 'dr-pending', 'table-dr-pending', 'other', true
    )
    SQL;
$statement = $db->prepare($samples . "\n" . file_get_contents(__DIR__ . '/payout.sql'));
$rows = [];
foreach ([0, 1, 2] as $copies) {
    $statement->execute(['copies' => $copies, 'match_id' => 'match-' . str_repeat('0', 32)]);
    $rows[] = implode('|', $statement->fetch(PDO::FETCH_NUM));
}
echo json_encode($rows, JSON_THROW_ON_ERROR) . PHP_EOL;
