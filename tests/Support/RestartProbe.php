<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use RuntimeException;

final readonly class RestartProbe
{
    public function prepare(): void
    {
        $app = (new Fixtures())->seed();
        $ada = new GameRequests(new HttpClient(getenv('ADA_TOKEN')));
        $bob = new GameRequests(new HttpClient(getenv('BOHDAN_TOKEN')));
        $ada->act('join', ['seat' => 2]);
        $bob->act('join', ['seat' => 5]);
        $ada->act('ready');
        $bob->act('ready');
        $ada->act('start');
        $ada->act('act', ['action' => 'call', 'arguments' => []]);
        $view = (new HttpClient(getenv('ADA_TOKEN')))->request('GET', '/items/holdem-one');
        $state = $app->cards->runtime->store->find('table-holdem-one')->match()->toArray();
        file_put_contents('storage/restart-state.json', json_encode(['view' => $view->data,
            'worker' => $view->headers['x-worker-id'], 'match' => $state], JSON_THROW_ON_ERROR));
        chmod('storage/restart-state.json', 0600);
    }

    public function verify(): void
    {
        $client = new HttpClient(getenv('ADA_TOKEN'));
        $this->waitForServer($client);
        $before = json_decode(file_get_contents('storage/restart-state.json'), true, 64, JSON_THROW_ON_ERROR);
        $after = $client->request('GET', '/items/holdem-one');
        $app = new Application((new Connection())->open());
        $state = $app->cards->runtime->store->find('table-holdem-one')->match()->toArray();
        if ($before['worker'] === $after->headers['x-worker-id'] || $before['view'] !== $after->data || $before['match'] !== $state) {
            throw new RuntimeException('Worker restart failed to preserve the exact private state and authorized view.');
        }
        (new GameRequests(new HttpClient(getenv('BOHDAN_TOKEN'))))->act('act', ['action' => 'check', 'arguments' => []]);
        file_put_contents('reports/restart.json', json_encode(['before' => $before['worker'],
            'after' => $after->headers['x-worker-id'], 'exact_state_and_rng' => true, 'next_legal_command' => true], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        echo "Octane restart preserved private state and RNG; the next legal move succeeded.\n";
    }

    private function waitForServer(HttpClient $client): void
    {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            try {
                if ($client->request('GET', '/health')->status === 200) {
                    return;
                }
            } catch (RuntimeException) {
            }
            usleep(100000);
        }
        throw new RuntimeException('The restarted Octane worker did not become ready.');
    }
}
