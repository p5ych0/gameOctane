<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use RuntimeException;
use Throwable;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/MixedFixture.php';
require __DIR__ . '/HostedFixture.php';
require __DIR__ . '/FixtureState.php';
require __DIR__ . '/RecoveryHttp.php';
require __DIR__ . '/RecoveryResult.php';

final class FixtureFailure extends RuntimeException
{
}

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new FixtureFailure($reason);
    }
}

function digest(array $data): string
{
    return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
}

function remember(string $name, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    check(file_put_contents('storage/dr-' . $name . '.json', $json, LOCK_EX) === strlen($json), 'Cannot save fixture evidence');
}

function recall(string $name): array
{
    return json_decode(file_get_contents('storage/dr-' . $name . '.json'), true, 64, JSON_THROW_ON_ERROR);
}

function runFixture(string $mode): array
{
    check(getenv('APP_ENV') === 'testing' && getenv('INTEGRATION_RUN'), 'Expected guarded Octane test container');
    $state = new FixtureState(new Application((new Connection())->open()));
    if ($mode === 'seed' || $mode === 'paid') {
        check(is_dir('reports') || mkdir('reports', 0700), 'Cannot create the worker identity directory');
        (new MixedFixture($state->app))->seed($mode === 'paid');
        $checkpoint = $state->checkpoint();
        check($checkpoint['pending_complete'] === ($mode === 'paid'), 'Unexpected seed mode');
        remember('fixture', $checkpoint);

        return $checkpoint;
    }
    if (str_starts_with($mode, 'hosted-') || $mode === 'owner') {
        return (new HostedFixture($state->app))->run($mode);
    }
    $before = recall('fixture');
    if ($mode === 'drain') {
        $state->awaitCompletion();

        return ['drained' => true];
    }
    if ($mode === 'checkpoint') {
        check($state->checkpoint() === $before, 'Restored fixture does not match the checkpoint');

        return $before;
    }
    $http = new RecoveryHttp($state, $before);

    return match ($mode) {
        'ready' => $http->ready(),
        'play' => $http->play(),
        'verify' => (new RecoveryResult($state, $http, $before))->verify(),
        default => throw new FixtureFailure('Unknown fixture operation'),
    };
}

umask(0077);
try {
    echo json_encode(runFixture($argv[1] ?? ''), JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    // Never include HTTP bodies, bind values, private game state or exception arguments.
    $reason = $error instanceof FixtureFailure ? $error->getMessage() : $error::class;
    fprintf(STDERR, "Fixture failed in %s, line %d. %s\n", basename($error->getFile()), $error->getLine(), $reason);
    exit(1);
}
