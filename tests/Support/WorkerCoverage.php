<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use Laravel\Octane\Events\RequestTerminated;
use P5ych0\GameOctane\Runtime\WorkerIdentity;
use RuntimeException;
use function pcov\collect;
use function pcov\start;
use function pcov\stop;

/** PCOV returns deltas. Retain only source line numbers and execution flags per worker. */
final readonly class WorkerCoverage
{
    public function handle(RequestTerminated $event): void
    {
        $this->save($event->app->make(WorkerIdentity::class)->id);
    }

    public function save(string $worker): void
    {
        $report = '/workspace/Work/gameOctane/reports/pcov-' . $worker . '.json';
        stop();
        $delta = collect();
        start();
        if ($delta === []) {
            return;
        }
        $coverage = is_file($report) ? json_decode(file_get_contents($report), true, 32, JSON_THROW_ON_ERROR) : [];
        $root = dirname(__DIR__, 2) . '/src/';
        foreach ($delta as $path => $lines) {
            if (!str_starts_with($path, $root)) {
                continue;
            }
            $name = substr($path, strlen($root));
            foreach ($lines as $number => $status) {
                $coverage[$name][$number] = max($coverage[$name][$number] ?? -1, $status);
            }
        }
        if (file_put_contents($report . '.tmp', json_encode($coverage, JSON_THROW_ON_ERROR)) === false
            || !rename($report . '.tmp', $report)
        ) {
            throw new RuntimeException('Could not persist server coverage.');
        }
    }
}
