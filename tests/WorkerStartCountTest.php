<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use PDO;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameOctane\Runtime\BackgroundWorker;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class WorkerStartCountTest extends HttpTestCase
{
    public static function phases(): array
    {
        return [['initialization'], ['start']];
    }

    #[DataProvider('phases')]
    public function testFailureBeforeHandlerEntryDoesNotCountAsAHandlerStart(string $phase): void
    {
        $db = $this->app->unit->connection();
        $run = $db->query('SELECT run_id FROM integration_guard')->fetchColumn();
        $db->exec("INSERT INTO work_schedule(kind,subject,ready_at) VALUES ('maintenance','before-handler',work_time())");
        $this->injectFailure($db, $phase);
        try {
            $count = (new BackgroundWorker(ProviderMode::Success))->poll();
        } finally {
            $db->exec('DROP TRIGGER fail_before_handler ON work_schedule; DROP FUNCTION fail_before_handler()');
            $db->prepare('UPDATE integration_guard SET run_id=?')->execute([$run]);
        }
        self::assertSame(0, $count);
        self::assertSame(1, $db->query("SELECT failures FROM work_schedule WHERE subject='before-handler'")->fetchColumn());
        self::assertNull($db->query("SELECT lease FROM work_schedule WHERE subject='before-handler'")->fetchColumn());
    }

    private function injectFailure(PDO $db, string $phase): void
    {
        // Deliberately invalid identity makes construction fail closed; finally restores this isolated run.
        $effect = $phase === 'initialization'
            ? "UPDATE integration_guard SET run_id='injected-invalid-run';"
            : "RAISE EXCEPTION 'Injected failure before handler entry';";
        $condition = $phase === 'initialization' ? 'NEW.lease IS DISTINCT FROM OLD.lease' : 'NEW.lease = OLD.lease';
        $db->exec("CREATE FUNCTION fail_before_handler() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                $effect
                RETURN NULL;
            END;
            \$\$;
            CREATE TRIGGER fail_before_handler AFTER UPDATE ON work_schedule FOR EACH ROW
                WHEN (NEW.lease IS NOT NULL AND $condition) EXECUTE FUNCTION fail_before_handler()");
    }
}
