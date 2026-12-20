<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use PDO;
use PDOStatement;
use RuntimeException;

require_once __DIR__ . '/LoadTargets.php';

/** One process with its own database session. No producer or worker runs on its polling loop. */
final class LoadSampler
{
    private const int PAUSE_US = 5000;
    private PDOStatement $statement;
    private array $samples = [];
    private array $polls = [];
    private int $connections = 0;
    private int $oldest = 0;
    private int $failures = 0;

    public function __construct(private readonly PDO $db, private readonly bool $stream)
    {
    }

    public function run(int $count): array
    {
        $until = hrtime(true) + 120_000_000_000;
        $this->db->exec('CREATE TEMP TABLE observed(kind text, subject text, PRIMARY KEY(kind, subject))');
        $this->statement = $this->db->prepare($this->query());
        $this->sample();
        echo "ready\n";
        while (count($this->samples) < $count) {
            if (hrtime(true) > $until) {
                throw new RuntimeException('Incomplete committed sample set.');
            }
            usleep(self::PAUSE_US);
            $this->sample();
        }

        return [
            'samples' => $this->samples,
            'polls' => $this->polls,
            'observer_pause_us' => self::PAUSE_US,
            'observer_peak_bytes' => memory_get_peak_usage(),
            'peak_observed_connections' => $this->connections,
            'oldest_due_seconds' => $this->stream ? $this->oldest : null,
            'max_observed_failures_lower_bound' => $this->stream ? $this->failures : null,
        ];
    }

    private function sample(): void
    {
        $begin = hrtime(true);
        $this->statement->execute();
        $rows = $this->statement->fetchAll(PDO::FETCH_ASSOC);
        $end = hrtime(true);
        $this->polls[] = ['start_ns' => $begin, 'end_ns' => $end, 'sql_us' => ($end - $begin) / 1000,
            'statement_at' => $rows[0]['statement_at']];
        $this->connections = max($this->connections, $rows[0]['connections']);
        $this->oldest = max($this->oldest, $rows[0]['oldest']);
        $this->failures = max($this->failures, $rows[0]['failures']);
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                unset($row['connections'], $row['oldest'], $row['failures']);
                $this->samples[] = $row;
            }
        }
    }

    private function query(): string
    {
        $pressure = $this->stream
            ? '(SELECT coalesce(max(work_time()-ready_at),0) FROM work_schedule WHERE ready_at<=work_time()) AS oldest,
                (SELECT coalesce(sum(failures),0)::bigint FROM work_schedule WHERE failures>0) AS failures'
            : '0 AS oldest, 0 AS failures';
        // Record only terminal rows that are visible in the same snapshot as their domain effect.
        return "WITH fresh AS (
            INSERT INTO observed SELECT d.kind,d.subject FROM load_finished d
            WHERE NOT EXISTS (SELECT 1 FROM observed o WHERE (o.kind,o.subject)=(d.kind,d.subject))
            AND CASE d.kind
                WHEN 'maintenance' THEN EXISTS (SELECT 1 FROM game_tables t WHERE t.id=d.subject AND " . LoadTargets::RELEASED . " OFFSET 0)
                WHEN 'transfer' THEN EXISTS (SELECT 1 FROM player_records WHERE kind='outbox' AND id=d.subject
                    AND (document::json->>'complete')::boolean)
                WHEN 'settlement' THEN EXISTS (SELECT 1 FROM settlement_jobs WHERE match_id=d.subject AND complete)
            END RETURNING kind,subject
        ), events AS (
            SELECT f.kind,f.subject AS id,extract(epoch FROM c.command_at) AS command_at,
                extract(epoch FROM c.created_at) AS created_at,extract(epoch FROM pg_xact_commit_timestamp(c.xmin)) AS enqueued_at,
                extract(epoch FROM d.finished_at) AS effect_at,extract(epoch FROM pg_xact_commit_timestamp(d.xmin)) AS committed_at
            FROM fresh f JOIN load_created c USING(kind,subject) JOIN load_finished d USING(kind,subject)
        )
        SELECT events.*,extract(epoch FROM clock_timestamp()) AS observed_at,
            extract(epoch FROM statement_timestamp()) AS statement_at,
            (SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()) AS connections,
            $pressure
        FROM (VALUES (1)) AS poll(dummy) LEFT JOIN events ON true";
    }
}
