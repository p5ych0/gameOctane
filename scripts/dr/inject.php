<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\DemoProvider;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use RuntimeException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/MixedFixture.php';

function lostReply(Application $app, string $id): void
{
    $provider = new DemoProvider($app->unit, ProviderMode::TimeoutAfterSuccess);
    $row = $app->players->store->read(RecordKind::Transfer, $id);
    $request = TransferRequest::fromArray($row['request']);
    try {
        if ($id === MixedFixture::CREDIT) {
            $provider->topUp($request);
        } else {
            $provider->withdraw($request);
        }
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'The remote effect committed, but its response was lost.') {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('Expected a lost provider response.');
}

$mode = $argv[1];
$app = new Application((new Connection())->open(), providerMode: $mode === 'timeout' ? ProviderMode::TimeoutAfterSuccess : ProviderMode::Unavailable);
if ($mode === 'lease' || $mode === 'retry') {
    $queue = new WorkSchedule($app->unit);
    $jobs = $queue->claim('settlement');
    if (count($jobs) !== 1 || !$queue->start($jobs[0])) {
        throw new RuntimeException('Expected one due settlement.');
    }
    if ($mode === 'retry') {
        $queue->failed($jobs[0]);
    }
} elseif ($mode === 'marker') {
    $scenario = new Scenario(new Application((new Connection())->open()));
    $scenario->player(new PlayerContext(new PlayerId('9999'), 'marker'), 'Backup boundary', 10);
} elseif (in_array($mode, ['unavailable', 'lost', 'timeout'], true)) {
    foreach ([MixedFixture::CREDIT, MixedFixture::DEBIT] as $id) {
        if ($mode === 'lost') {
            lostReply($app, $id);
        } else {
            $app->players->worker->dispatch(new OperationId($id));
        }
    }
} else {
    throw new RuntimeException('Unknown test setup.');
}
