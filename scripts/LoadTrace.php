<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use PDO;
use RuntimeException;

final class LoadTrace
{
    private mixed $process;
    private mixed $output;
    private array $report;

    public function __construct(int $jobs, bool $stream = false)
    {
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/load-sampler.php', (string) $jobs, $stream ? 'stream' : 'burst'],
            [1 => ['pipe', 'w']], $pipes);
        $this->output = $pipes[1];
        stream_set_timeout($this->output, 130);
        if (fgets($this->output) !== "ready\n") {
            $this->cancel();
            throw new RuntimeException('Observer did not start.');
        }
    }

    public function __destruct()
    {
        $this->cancel();
    }

    private function cancel(): void
    {
        if (is_resource($this->output)) {
            fclose($this->output);
        }
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function collect(): void
    {
        $data = stream_get_contents($this->output);
        fclose($this->output);
        if (proc_close($this->process) !== 0) {
            throw new RuntimeException('Observer failed.');
        }
        $this->report = json_decode($data, true, 16, JSON_THROW_ON_ERROR);
    }

    public function verify(PDO $db, array $workers, array $expected, ?float $burstStart = null): array
    {
        $calls = array_merge(...array_column($workers, 'handlers'));
        $claims = $db->query('SELECT kind, subject AS id, extract(epoch FROM at_time) AS claimed_at,
            extract(epoch FROM pg_xact_commit_timestamp(xmin)) AS assigned_at FROM load_claims')->fetchAll(PDO::FETCH_ASSOC);
        $created = $db->query('SELECT kind,subject AS id FROM load_created')->fetchAll(PDO::FETCH_ASSOC);
        $keys = self::index($expected);
        foreach ([$claims, $created, $calls, $this->report['samples']] as $rows) {
            LoadObservation::requireComposition(array_keys($keys), array_keys(self::index($rows)));
        }
        $jobs = self::index($calls);
        $assigned = self::index($claims);
        $samples = [];
        foreach (self::index($this->report['samples']) as $key => $sample) {
            $samples[] = self::timing($sample + $assigned[$key] + $jobs[$key], $burstStart);
        }

        return compact('samples', 'claims') + $this->report;
    }

    private static function index(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $key = $row['kind'] . ':' . $row['id'];
            if (isset($result[$key])) {
                throw new RuntimeException('Repeated job in the successful load fixture.');
            }
            $result[$key] = $row;
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    public static function timing(array $row, ?float $burstStart): array
    {
        $origin = $burstStart ?? (float) $row['enqueued_at'];
        $previous = 0;
        foreach (['command_at', 'created_at', 'enqueued_at', 'claimed_at', 'assigned_at', 'started_at',
            'effect_at', 'committed_at', 'observed_at'] as $field) {
            if (!is_numeric($row[$field] ?? null) || $row[$field] < $previous) {
                throw new RuntimeException('Incomplete or non-monotonic job trace.');
            }
            $previous = $row[$field];
        }
        if (!is_numeric($row['returned_at'] ?? null) || $origin > $row['claimed_at'] || $row['returned_at'] < $row['committed_at']) {
            throw new RuntimeException('Invalid job timing boundaries.');
        }

        return $row + [
            'creation_ms' => 1000 * ($row['enqueued_at'] - $row['command_at']),
            'origin_at' => $origin,
            'assignment_ms' => 1000 * ($row['assigned_at'] - $origin),
            'queue_ms' => 1000 * ($row['assigned_at'] - $row['enqueued_at']),
            'dispatch_ms' => 1000 * ($row['started_at'] - $row['assigned_at']),
            'handler_ms' => 1000 * ($row['returned_at'] - $row['started_at']),
            'observer_ms' => 1000 * ($row['observed_at'] - $row['committed_at']),
            'commit_ms' => 1000 * ($row['committed_at'] - $origin),
            'commit_observed_ms' => 1000 * ($row['observed_at'] - $origin),
        ];
    }
}
