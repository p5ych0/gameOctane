<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

if (!extension_loaded('pcov')) {
    exit(0);
}

function mergeWorker(string $worker, array &$coverage): void
{
    $path = 'reports/pcov-' . $worker . '.json';
    $files = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    if ($files === []) {
        throw new RuntimeException('Missing worker coverage.');
    }
    foreach ($files as $file => $lines) {
        foreach ($lines as $number => $status) {
            if ($status === 1 || $status === -1) {
                $coverage[$file][$number] = max($coverage[$file][$number] ?? -1, $status);
            }
        }
    }
}

$restart = json_decode(file_get_contents('reports/restart.json'), true, 16, JSON_THROW_ON_ERROR);
$coverage = [];
foreach (['before', 'peer_before', 'after', 'peer_after'] as $key) {
    mergeWorker($restart[$key], $coverage);
}
mergeWorker('background', $coverage);
$summary = ['covered' => 0, 'executable' => 0, 'files' => []];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('src')) as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $name = substr($file->getPathname(), strlen('src/'));
    $lines = $coverage[$name] ?? throw new RuntimeException('Missing server coverage for ' . $name);
    $covered = count(array_filter($lines, static fn (int $status): bool => $status === 1));
    $summary['covered'] += $covered;
    $summary['executable'] += count($lines);
    $summary['files'][$name] = ['covered' => $covered, 'executable' => count($lines)];
}
ksort($summary['files']);
$summary['percent'] = round(100 * $summary['covered'] / $summary['executable'], 2);
$json = json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
if (file_put_contents('reports/coverage.json', $json) === false) {
    throw new RuntimeException('Could not save server coverage.');
}
echo $json;
