<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use PDO;

final class SlowBatchLeaseTest extends HttpTestCase
{
    public function testTwoProcessesSkipExpiredBatchTokensAfterFiveSecondHandlers(): void
    {
        $s = new Scenario($this->app);
        $db = $this->app->unit->connection();
        foreach (range(0, 7) as $n) {
            $s->withdraw($s->first, 10, 'slow-' . $n);
        }
        $this->delayProvider($db);
        $children = [];
        $started = hrtime(true);
        try {
            $children[] = $this->spawn('once');
            $this->awaitClaim($db);
            $children[] = $this->spawn('drain');
            $reports = array_map($this->finish(...), $children);
            self::assertGreaterThan(0, $reports[0]['handler_starts']);
            self::assertLessThan(8, $reports[0]['handler_starts']);
            self::assertSame(8, array_sum(array_column($reports, 'handler_starts')));
            self::assertSame(8, $db->query("SELECT count(*) FROM provider_remote WHERE operation_id LIKE 'slow-%'")->fetchColumn());
            self::assertSame(8, (int) $db->query("SELECT sum((document::json->>'attempts')::int)
                FROM player_records WHERE kind='outbox' AND id LIKE 'slow-%'")->fetchColumn());
            self::assertSame(2840, $s->balance($s->first)->available->units);
            self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
            (new LedgerAudit($this->app->players->store))->verify();
            $this->saveReport($db, $reports, $started);
        } finally {
            foreach ($children as [$process, $pipe]) {
                if (is_resource($process)) {
                    proc_terminate($process, 9);
                    proc_close($process);
                }
            }
            $db->exec('DROP TRIGGER slow_provider ON provider_remote; DROP FUNCTION slow_provider()');
        }
    }

    private function saveReport(PDO $db, array $workers, int $started): void
    {
        $report = ['workers' => $workers, 'elapsed_seconds' => (hrtime(true) - $started) / 1e9,
            'provider_effects' => $db->query("SELECT count(*) FROM provider_remote WHERE operation_id LIKE 'slow-%'")->fetchColumn(),
            'outbox_attempts' => (int) $db->query("SELECT sum((document::json->>'attempts')::int)
                FROM player_records WHERE kind='outbox' AND id LIKE 'slow-%'")->fetchColumn()];
        self::assertNotFalse(file_put_contents('reports/slow-batch.json', json_encode($report, JSON_THROW_ON_ERROR)));
    }

    private function delayProvider(PDO $db): void
    {
        $db->exec(<<<'SQL'
            CREATE FUNCTION slow_provider() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_sleep(5);
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER slow_provider BEFORE INSERT ON provider_remote
            FOR EACH ROW WHEN (NEW.operation_id LIKE 'slow-%') EXECUTE FUNCTION slow_provider()
            SQL);
    }

    private function spawn(string $mode): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Support/slow-batch-worker.php', $mode], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        return [$process, $pipes[1]];
    }

    private function awaitClaim(PDO $db): void
    {
        $until = microtime(true) + 10;
        do {
            $count = $db->query("SELECT count(*) FROM work_schedule WHERE subject LIKE 'slow-%' AND lease IS NOT NULL")->fetchColumn();
            if ($count === 8) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $until);
        self::fail('First process never claimed its full group.');
    }

    private function finish(array $child): array
    {
        [$process, $pipe] = $child;
        stream_set_timeout($pipe, 75);
        $json = stream_get_contents($pipe);
        fclose($pipe);
        self::assertSame(0, proc_close($process), $json);

        return json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    }
}
