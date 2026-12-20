<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;

final class PausedRoomHttpTest extends HttpTestCase
{
    public function testFundingHintsFollowTheRoomAcrossRequestsOnTheSamePeer(): void
    {
        $funded = new HttpClient(getenv('BOHDAN_TOKEN'), 'http://peer:8000');
        $empty = new HttpClient(getenv('SPECTATOR_TOKEN'), 'http://peer:8000');
        $command = $this->envelope($funded, 'join', ['seat' => 2]);
        $this->checkAdmission($funded, $empty, true);
        $this->change('pause-room');
        $this->checkAdmission($funded, $empty, false);
        self::assertSame(409, $funded->request('POST', '/commands', $command)->status);
        self::assertSame(0, $funded->request('GET', '/me')->data['balance']['reserved_play']);
        $this->change('open-room');
        $this->checkAdmission($funded, $empty, true);
    }

    private function checkAdmission(HttpClient $funded, HttpClient $empty, bool $open): void
    {
        foreach ([$funded, $empty] as $guest) {
            $response = $guest->request('GET', '/items/holdem-one');
            self::assertSame(200, $response->status);
            self::assertSame('no', $response->headers['x-transaction-active']);
            self::assertSame($open, $response->data['accepting']);
            $data = $response->data['engine']['data'];
            self::assertSame($open && $guest === $funded, in_array('join', $data['actions'], true));
            self::assertSame($open && $guest === $empty, isset($data['funding_requirement']));
            if (isset($data['funding_requirement'])) {
                self::assertSame('join', $data['funding_requirement']['action']);
                self::assertSame(1200, $data['funding_requirement']['deficit']);
            }
        }
    }

    public function testPauseAcrossWorkersStopsPreparationButKeepsExitAndActivePlay(): void
    {
        $peer = new HttpClient(getenv('BOHDAN_TOKEN'), 'http://peer:8000');
        $this->act($this->ada, 'join', ['seat' => 2]);
        $this->act($peer, 'join', ['seat' => 5]);
        $this->act($this->ada, 'ready');
        $beforePause = $this->envelope($peer, 'ready');
        $this->change('pause-room');
        self::assertNotContains('join', $this->actions($this->observer));
        self::assertNotContains('ready', $this->actions($peer));
        self::assertNotContains('unready', $this->actions($this->ada));
        self::assertContains('leave', $this->actions($peer));
        self::assertSame(409, $peer->request('POST', '/commands', $beforePause)->status);
        $this->act($peer, 'leave');
        self::assertSame(0, $peer->request('GET', '/me')->data['balance']['reserved_play']);
        $this->change('open-room');
        self::assertContains('join', $this->actions($peer));
        $this->act($peer, 'join', ['seat' => 5]);
        $this->act($this->ada, 'ready');
        $this->act($peer, 'ready');
        $this->change('pause-room');
        self::assertNotContains('start', $this->actions($this->ada));
        $this->change('open-room');
        self::assertContains('start', $this->actions($this->ada));
        $this->act($this->ada, 'start');
        $this->change('pause-room');
        self::assertContains('act', $this->actions($this->ada));
        $end = $this->act($this->ada, 'act', ['action' => 'fold', 'arguments' => []]);
        self::assertSame('settling', $end->data['engine']['data']['status']);
    }

    private function actions(HttpClient $client): array
    {
        $response = $client->request('GET', '/items/holdem-one');
        self::assertSame(200, $response->status);

        return $response->data['engine']['data']['actions'];
    }

    private function change(string $kind): void
    {
        $room = $this->ada->request('GET', '/rooms/mixed')->data;
        $response = $this->ada->request('POST', '/commands', [
            'id' => $kind . '-' . $room['revision'],
            'kind' => $kind,
            'target' => 'mixed',
            'roomRevision' => $room['revision'],
            'arguments' => [],
        ]);
        self::assertSame(200, $response->status, json_encode($response->data));
    }
}
