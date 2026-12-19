<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GameOctane\Tests\Support\LeaseProcess;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use PDO;

final class RunningTransferLeaseTest extends HttpTestCase
{
    public function testRunningHandlerOutlivesHostLeaseWhileOutboxPreventsDuplicateSend(): void
    {
        $s = new Scenario($this->app);
        $s->withdraw($s->first, 10, 'running-transfer');
        $db = $this->app->unit->connection();
        $db->exec("DELETE FROM work_schedule WHERE subject <> 'running-transfer'");
        $this->delayProvider($db);
        $children = [];
        $started = hrtime(true);
        try {
            $children[] = new LeaseProcess();
            LeaseProcess::await($db, "SELECT count(*) FROM pg_stat_activity WHERE wait_event='PgSleep'");
            usleep(31000000);
            self::assertGreaterThan(60, (int) $db->query("SELECT ready_at-work_time() FROM work_schedule
                WHERE subject='running-transfer'")->fetchColumn());
            // A normal transfer wake is postponed to the 120-second outbox lease; inject a duplicate host wake.
            $db->exec("UPDATE work_schedule SET ready_at=work_time(), lease=NULL WHERE subject='running-transfer'");
            $children[] = new LeaseProcess();
            $second = $children[1]->finish();
            self::assertSame(1, $second['handler_starts']);
            self::assertSame(0, $db->query("SELECT count(*) FROM provider_remote WHERE operation_id='running-transfer'")->fetchColumn());
            $first = $children[0]->finish();
            self::assertSame(1, $first['handler_starts']);
            $this->verify($db, $s, [$first, $second], $started);
        } finally {
            foreach ($children as $child) {
                $child->cleanup();
            }
            $db->exec('DROP TRIGGER running_provider ON provider_remote; DROP FUNCTION running_provider()');
        }
    }

    private function delayProvider(PDO $db): void
    {
        $db->exec(<<<'SQL'
            CREATE FUNCTION running_provider() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_sleep(35);
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER running_provider BEFORE INSERT ON provider_remote
            FOR EACH ROW WHEN (NEW.operation_id = 'running-transfer') EXECUTE FUNCTION running_provider()
            SQL);
    }

    private function verify(PDO $db, Scenario $s, array $workers, int $started): void
    {
        $elapsed = (hrtime(true) - $started) / 1e9;
        $attempts = (int) $db->query("SELECT document::json->>'attempts' FROM player_records
            WHERE kind='outbox' AND id='running-transfer'")->fetchColumn();
        $effects = $db->query("SELECT count(*) FROM provider_remote WHERE operation_id='running-transfer'")->fetchColumn();
        self::assertGreaterThanOrEqual(35, $elapsed);
        self::assertSame(1, $attempts);
        self::assertSame(1, $effects);
        self::assertSame(2980, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        (new LedgerAudit($this->app->players->store))->verify();
        $report = ['elapsed_seconds' => $elapsed, 'provider_delay_seconds' => 35,
            'second_wake' => 'explicit duplicate host wake after 31 real seconds; normal outbox wake remains 120 seconds',
            'workers' => $workers, 'handler_starts' => 2, 'outbox_attempts' => $attempts, 'provider_effects' => $effects];
        self::assertNotFalse(file_put_contents('reports/running-transfer.json', json_encode($report, JSON_THROW_ON_ERROR)));
    }
}
