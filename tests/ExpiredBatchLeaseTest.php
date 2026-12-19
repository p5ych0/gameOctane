<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class ExpiredBatchLeaseTest extends HttpTestCase
{
    public static function invalidation(): array
    {
        return ['elapsed lease' => [false], 'replacement token' => [true]];
    }

    #[DataProvider('invalidation')]
    public function testAnExpiredBatchCannotStartRemainingHandlers(bool $replace): void
    {
        $s = new Scenario($this->app);
        $db = $this->app->unit->connection();
        foreach (range(0, 7) as $n) {
            $s->withdraw($s->first, 10, 'batch-' . $n);
        }
        $this->invalidateAfterFirstCommit($db, $replace);
        try {
            $first = new BackgroundWorker(ProviderMode::Success);
            self::assertSame(1, $first->poll(), 'Only the first handler still owns a valid lease.');
            self::assertSame(1, $db->query("SELECT count(*) FROM provider_remote WHERE operation_id LIKE 'batch-%'")->fetchColumn());
            self::assertSame(140, $s->balance($s->first)->reservedForWithdrawal->units);
            $second = new BackgroundWorker(ProviderMode::Success);
            self::assertSame(7, $second->poll());
            self::assertSame(0, $first->poll());
            self::assertSame(8, $db->query("SELECT count(*) FROM provider_remote WHERE operation_id LIKE 'batch-%'")->fetchColumn());
            self::assertSame(2840, $s->balance($s->first)->available->units);
            self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
            (new LedgerAudit($this->app->players->store))->verify();
        } finally {
            $db->exec('DROP TRIGGER expire_batch ON work_schedule; DROP FUNCTION expire_batch()');
        }
    }

    private function invalidateAfterFirstCommit(PDO $db, bool $replace): void
    {
        // Deterministic barrier models time spent on earlier jobs without a 35-second test sleep.
        $token = $replace ? ", lease = 'replacement-worker'" : '';
        $db->exec("CREATE FUNCTION expire_batch() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                UPDATE work_schedule SET ready_at = work_time() - 1 $token
                WHERE kind = 'transfer' AND subject LIKE 'batch-%';
                RETURN NULL;
            END;
            \$\$;
            CREATE TRIGGER expire_batch AFTER DELETE ON work_schedule
            FOR EACH ROW WHEN (OLD.subject = 'batch-0') EXECUTE FUNCTION expire_batch()");
    }
}
