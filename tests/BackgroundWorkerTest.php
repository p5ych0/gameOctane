<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Storage\RecordKind;
use RuntimeException;

final class BackgroundWorkerTest extends HttpTestCase
{
    public function testCrashAfterClaimAndOneBrokenJobCannotLoseOrRepeatOtherWithdrawals(): void
    {
        $s = new Scenario($this->app);
        $db = $this->app->unit->connection();
        foreach (['aa', 'zz'] as $id) {
            $s->withdraw($s->first, 10, $id);
        }
        $db->exec("INSERT INTO work_schedule(kind,subject,ready_at) VALUES ('transfer','missing',work_time())");
        $this->killAfterClaim();
        $worker = new BackgroundWorker(ProviderMode::Success);
        self::assertSame(0, $worker->poll());
        self::assertSame(40, $s->balance($s->first)->reservedForWithdrawal->units);
        // Advance only the expired host leases. The outbox and the provider remain unchanged.
        self::assertSame(3, $db->exec("UPDATE work_schedule SET ready_at=work_time() WHERE lease IS NOT NULL"));
        self::assertSame(3, $worker->poll());
        self::assertSame(1, $db->query("SELECT failures FROM work_schedule WHERE subject='missing'")->fetchColumn());
        self::assertSame(2960, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        foreach (['aa', 'zz'] as $id) {
            $work = $this->app->players->store->read(RecordKind::Outbox, $id);
            self::assertSame(1, $work['attempts']);
            self::assertTrue($work['complete']);
            $s->withdraw($s->first, 10, $id);
        }
        self::assertSame(2960, $s->balance($s->first)->available->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testMeasurementFailureCannotRescheduleACommittedWithdrawal(): void
    {
        $s = new Scenario($this->app);
        $s->withdraw($s->first, 10, 'traced');
        $worker = new BackgroundWorker(ProviderMode::Success);
        try {
            $worker->poll(static function (string $kind, string $id, float $start, float $end): void {
                self::assertSame(['transfer', 'traced'], [$kind, $id]);
                self::assertGreaterThanOrEqual($start, $end);
                throw new RuntimeException('Failed to save timing.');
            });
            self::fail('Expected the timing error.');
        } catch (RuntimeException $error) {
            self::assertSame('Failed to save timing.', $error->getMessage());
        }
        self::assertSame(0, $worker->poll());
        self::assertSame(2980, $s->balance($s->first)->available->units);
        self::assertSame(1, $this->app->players->store->read(RecordKind::Outbox, 'traced')['attempts']);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function killAfterClaim(): void
    {
        $child = proc_open([PHP_BINARY, __DIR__ . '/Support/claim-and-wait.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            stream_set_timeout($pipes[1], 10);
            self::assertSame("3\n", fgets($pipes[1]));
            self::assertTrue(proc_get_status($child)['running']);
        } finally {
            proc_terminate($child, 9);
            fclose($pipes[1]);
            proc_close($child);
        }
    }
}
