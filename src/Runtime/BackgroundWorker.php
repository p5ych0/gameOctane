<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Runtime;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Transfer\TransferOutbox;
use PDO;
use Throwable;

/** Only scan positions survive a poll. Each job rechecks its durable state under its own locks. */
final class BackgroundWorker
{
    private const int BATCH = 50;
    private string $afterItem = '';
    private string $afterMatch = '';

    public function __construct(private readonly ProviderMode $providerMode)
    {
    }

    public function poll(): void
    {
        $scan = $this->application();
        $pdo = $scan->unit->connection();
        $tables = $this->page($pdo, <<<'SQL'
            SELECT c.id FROM catalog_records c
            JOIN game_tables t ON t.id = c.instance_id
            WHERE c.kind = 'item' AND c.engine_id = 'cards' AND c.status <> 'removed'
              AND t.status IN ('waiting', 'running', 'paused')
              AND EXISTS (SELECT 1 FROM table_seats s WHERE s.table_id = t.id)
              AND c.id COLLATE "C" > ?
            ORDER BY c.id COLLATE "C" LIMIT ?
            SQL, $this->afterItem);
        foreach ($tables as $item) {
            $this->attempt('maintenance', static function (Application $job) use ($item): void {
                $catalog = new CatalogRepository(new PgCatalogStore($job->unit));
                (new TableMaintenance($job->cards->runtime, $catalog))->expire(new ItemId($item));
            });
        }
        $matches = $this->page($pdo, <<<'SQL'
            SELECT match_id FROM settlement_jobs
            WHERE NOT complete AND match_id > ? ORDER BY match_id LIMIT ?
            SQL, $this->afterMatch);
        foreach ($matches as $match) {
            $this->attempt('settlement', static fn (Application $job): array => $job->settlements->run($match));
        }
        $outbox = new TransferOutbox($scan->players->store, $scan->clock);
        foreach ($outbox->due(self::BATCH) as $id) {
            $this->attempt('transfer', static function (Application $job) use ($id): void {
                $job->players->worker->dispatch($id);
            });
        }
    }

    private function application(): Application
    {
        // PgUnit verifies the isolated run identity on each connection.
        return new Application((new Connection())->open(), providerMode: $this->providerMode);
    }

    private function page(PDO $pdo, string $sql, string &$cursor): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute([$cursor, self::BATCH]);
        $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        $cursor = count($ids) === self::BATCH ? $ids[array_key_last($ids)] : '';

        return $ids;
    }

    private function attempt(string $kind, callable $handle): void
    {
        try {
            $handle($this->application());
        } catch (Throwable $failure) {
            // A failed job remains durable. Keep serving other jobs without logging private payloads.
            fprintf(STDERR, "Background %s failed (%s). Retrying on the next sweep.\n", $kind, $failure::class);
        }
    }
}
