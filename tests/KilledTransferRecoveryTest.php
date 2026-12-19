<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GameOctane\Tests\Support\LeaseProcess;
use P5ych0\GamePlayer\Funds\Accounts;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use PDO;

final class KilledTransferRecoveryTest extends HttpTestCase
{
    public function testSigkillAfterCommittedProviderEffectRecoversWithoutAnotherEffect(): void
    {
        $s = new Scenario($this->app);
        $request = $s->withdraw($s->first, 10, 'killed-effect');
        $db = $this->app->unit->connection();
        $db->exec("DELETE FROM work_schedule WHERE subject <> 'killed-effect'");
        $pid = $this->app->unit->run(function () use ($db, $request): int {
            (new Accounts($this->app->players->store))->lock([$request->player], $request->amount->asset, true);
            $child = new LeaseProcess();
            try {
                LeaseProcess::await($db, "SELECT count(*) FROM provider_remote WHERE operation_id='killed-effect'");
                self::assertSame('pending', $db->query("SELECT document::json->>'status' FROM player_records
                    WHERE kind='transfer' AND id='killed-effect'")->fetchColumn());

                return $child->kill();
            } finally {
                $child->cleanup();
            }
        });
        $this->expireTestLeases($db);
        $recovery = new LeaseProcess();
        try {
            $report = $recovery->finish();
        } finally {
            $recovery->cleanup();
        }
        self::assertSame(1, $report['handler_starts']);
        self::assertSame(1, $db->query("SELECT count(*) FROM provider_remote WHERE operation_id='killed-effect'")->fetchColumn());
        self::assertSame(2, (int) $db->query("SELECT document::json->>'attempts' FROM player_records WHERE kind='outbox' AND id='killed-effect'")->fetchColumn());
        self::assertSame(2980, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        (new LedgerAudit($this->app->players->store))->verify();
        $this->save($pid, $report);
    }

    private function expireTestLeases(PDO $db): void
    {
        // The process is already dead: advance only persisted test lease deadlines.
        $db->exec("UPDATE player_records SET document=jsonb_set(jsonb_set(document::jsonb,
            '{lease_until}', '0'), '{due_at}', '0')::text WHERE kind='outbox' AND id='killed-effect'");
    }

    private function save(int $pid, array $recovery): void
    {
        $report = ['killed_pid' => $pid, 'signal' => 9, 'barrier' => 'provider effect committed, local finalizer account lock held',
            'clock' => 'persisted lease deadlines explicitly expired only after process death',
            'outbox_attempts' => 2, 'provider_effects' => 1, 'recovery' => $recovery];
        self::assertNotFalse(file_put_contents('reports/killed-transfer.json', json_encode($report, JSON_THROW_ON_ERROR)));
    }
}
