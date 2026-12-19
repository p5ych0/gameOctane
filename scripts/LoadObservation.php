<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use PDO;
use RuntimeException;

/** Independent reader timestamps denote commit visibility, never the trigger's pre-commit event. */
final class LoadObservation
{
    private array $observed = [];
    private int $connections = 0;
    private array $expected;
    private string $controls;
    private array $capacities;

    public function __construct(private readonly PDO $db)
    {
        $this->expected = $db->query("SELECT 'table-' || item FROM copies WHERE template='late' ORDER BY item")->fetchAll(PDO::FETCH_COLUMN);
        $this->controls = $this->controlDigest();
        $this->capacities = $db->query("SELECT id, (listing->>'freeSeats')::integer +
            (listing->'data'->>'occupied')::integer AS capacity FROM game_tables
            WHERE id IN (SELECT 'table-' || item FROM copies WHERE template='late')")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function sample(): void
    {
        foreach ($this->db->query('SELECT id, clock_timestamp()::text AS observed FROM load_done') as $row) {
            $this->observed[$row['id']] ??= $row['observed'];
        }
        $current = (int) $this->db->query('SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()')->fetchColumn();
        $this->connections = max($this->connections, $current);
    }

    public function verify(): void
    {
        $remaining = $this->db->query("SELECT table_id FROM table_seats WHERE table_id IN
            (SELECT 'table-' || item FROM copies WHERE template='late') ORDER BY table_id")->fetchAll(PDO::FETCH_COLUMN);
        $removed = array_keys($this->observed);
        sort($removed, SORT_STRING);
        self::requireComposition($this->expected, $removed);
        if ($remaining !== [] || $this->controls !== $this->controlDigest()) {
            throw new RuntimeException('Released seats or unaffected table state disagree with the fixture.');
        }
        $rows = $this->db->query("SELECT id, document::json->'seats' AS seats, listing->>'freeSeats' AS free, listing->'data'->>'occupied' AS occupied
            FROM game_tables WHERE id IN (SELECT 'table-' || item FROM copies WHERE template='late')");
        foreach ($rows as $row) {
            if (json_decode($row['seats'], true, 64, JSON_THROW_ON_ERROR) !== []
                || (int) $row['occupied'] !== 0 || (int) $row['free'] !== $this->capacities[$row['id']]) {
                throw new RuntimeException('Released seat remains in the authoritative checkpoint.');
            }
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
            'peak_observed_connections' => $this->connections, 'observer_interval_us' => 5000];
    }

    private function controlDigest(): string
    {
        $query = $this->db->query("SELECT t.id, t.document, t.listing::text, s.player_id, s.participation_id
            FROM copies c JOIN game_tables t ON t.id='table-' || c.item
            LEFT JOIN table_seats s ON s.table_id=t.id WHERE c.template='idle' ORDER BY t.id,s.seat_number");
        $digest = hash_init('sha256');
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR));
        }

        return hash_final($digest);
    }
}
