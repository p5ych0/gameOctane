<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use PDO;
use RuntimeException;

require_once __DIR__ . '/LoadTargets.php';
require_once __DIR__ . '/LoadTrace.php';

/** Independent reader timestamps denote commit visibility, never the trigger's pre-commit event. */
final class LoadObservation
{
    private array $observed = [];
    private int $connections = 0;
    private array $expected;
    private string $controls;
    private array $capacities;
    private ?string $baseline = null;

    public function __construct(private readonly PDO $db, bool $singlePass = false)
    {
        $this->expected = $db->query("SELECT 'table-' || item FROM copies WHERE template='late' ORDER BY item")->fetchAll(PDO::FETCH_COLUMN);
        sort($this->expected, SORT_STRING);
        $this->controls = $this->controlDigest();
        if ($singlePass) {
            $this->baseline = $this->controlDigest('late');
        }
        $this->capacities = (new LoadTargets($db))->initial($this->expected);
    }

    public function expectedIds(): array
    {
        return $this->expected;
    }

    public function sample(): void
    {
        // Normal saves can delete and reinsert a seat in one transaction.
        $rows = $this->db->query('SELECT t.id, clock_timestamp()::text AS observed
            FROM load_done d JOIN game_tables t ON t.id=d.id WHERE ' . LoadTargets::RELEASED);
        while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
            $this->observed[$row['id']] ??= $row['observed'];
        }
        $current = (int) $this->db->query('SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()')->fetchColumn();
        $this->connections = max($this->connections, $current);
    }

    /** A zero-completion historical single pass must leave every target and control unchanged. */
    public function verifyUnchanged(): void
    {
        if ($this->observed !== [] || $this->baseline !== $this->controlDigest('late')
            || $this->controls !== $this->controlDigest()) {
            throw new RuntimeException('Historical single pass changed table state without completing the burst.');
        }
    }

    public function verify(): void
    {
        $removed = array_keys($this->observed);
        sort($removed, SORT_STRING);
        self::requireComposition($this->expected, $removed);
        (new LoadTargets($this->db))->verifyReleased($this->capacities);
        if ($this->controls !== $this->controlDigest()) {
            throw new RuntimeException('Unaffected table state disagrees with the fixture.');
        }
    }

    public static function requireComposition(array $expected, array $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException('Completed identifiers differ despite possibly equal counts.');
        }
    }

    public function report(string $start): array
    {
        $samples = [];
        $statement = $this->db->prepare('SELECT extract(epoch FROM (?::timestamptz - ?::timestamptz))*1000');
        foreach ($this->observed as $id => $time) {
            $statement->execute([$time, $start]);
            $samples[] = ['id' => $id, 'commit_observed_ms' => (float) $statement->fetchColumn()];
        }
        $claims = $this->db->prepare('SELECT kind, subject, extract(epoch FROM (min(at_time) - ?::timestamptz))*1000 AS claim_ms,
            count(*) AS attempts FROM load_claims GROUP BY kind,subject ORDER BY kind,subject');
        $claims->execute([$start]);

        return ['expected_ids' => $this->expected, 'samples' => $samples, 'claims' => $claims->fetchAll(PDO::FETCH_ASSOC),
            'peak_observed_connections' => $this->connections];
    }

    private function controlDigest(string $template = 'idle'): string
    {
        $query = $this->db->prepare("SELECT t.*, row_to_json(s)::text AS seat
            FROM copies c JOIN game_tables t ON t.id='table-' || c.item
            LEFT JOIN table_seats s ON s.table_id=t.id WHERE c.template=? ORDER BY t.id,s.seat_number");
        $query->execute([$template]);
        $digest = hash_init('sha256');
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR));
        }

        return hash_final($digest);
    }
}
