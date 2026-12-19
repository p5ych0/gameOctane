<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Runtime;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Identity\OperationId;
use Throwable;

final readonly class BackgroundWorker
{
    public function __construct(private ProviderMode $providerMode)
    {
    }

    public function poll(): int
    {
        $schedule = new WorkSchedule(new PgUnit((new Connection())->open()));
        $count = 0;
        foreach (['maintenance', 'settlement', 'transfer'] as $kind) {
            foreach ($schedule->claim($kind) as $work) {
                ++$count;
                try {
                    $this->process($work);
                } catch (Throwable $failure) {
                    fprintf(STDERR, "Background %s failed (%s). Scheduling retry.\n", $kind, $failure::class);
                    $schedule->failed($work);
                }
            }
        }

        return $count;
    }

    private function process(array $work): void
    {
        $job = new Application((new Connection())->open(), providerMode: $this->providerMode);
        $id = $work['subject'];
        if ($work['kind'] === 'transfer') {
            $job->players->worker->dispatch(new OperationId($id));
        } elseif ($work['kind'] === 'settlement') {
            $job->settlements->run($id);
        } else {
            $schedule = new WorkSchedule($job->unit);
            $catalog = new CatalogRepository(new PgCatalogStore($job->unit));
            $startedAt = $job->clock->now();
            (new TableMaintenance($job->cards->runtime, $catalog))->expire(new ItemId($schedule->item($id)));
            $schedule->checked($work, $startedAt);
        }
    }
}
