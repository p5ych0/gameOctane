<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use RuntimeException;

final readonly class GameRequests
{
    public function __construct(private HttpClient $client)
    {
    }

    public function envelope(string $action, array $arguments = [], string $id = 'holdem-one'): array
    {
        $response = $this->client->request('GET', '/items/' . $id);
        if ($response->status !== 200) {
            throw new RuntimeException('Cannot read command target: ' . json_encode($response->data));
        }
        $view = $response->data;
        if ($action === 'act') {
            $arguments += ['session_revision' => $view['engine']['data']['session_revision']];
        }
        if ($action === 'join') {
            $arguments += ['invite' => null];
        }

        return ['id' => bin2hex(random_bytes(12)), 'target' => $id, 'kind' => 'engine',
            'itemRevision' => $view['revision'], 'engineRevision' => $view['engine']['revision'],
            'sessionId' => $view['engine']['data']['session_id'] ?? null,
            'arguments' => ['instanceId' => $view['engine']['id'], 'action' => $action, 'arguments' => $arguments]];
    }

    public function act(string $action, array $arguments = [], string $id = 'holdem-one'): HttpResponse
    {
        $response = $this->client->request('POST', '/commands', $this->envelope($action, $arguments, $id));
        if ($response->status !== 200) {
            throw new RuntimeException('Command failed: ' . json_encode($response->data));
        }

        return $response;
    }
}
