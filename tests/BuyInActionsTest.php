<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GameOctane\Tests\Support\HttpTestCase;

final class BuyInActionsTest extends HttpTestCase
{
    public function testAChangedMinimumRequiresANewChoiceAcrossServers(): void
    {
        $this->configure(400);
        $this->act($this->bohdan, 'join', ['seat' => 2, 'buy_in' => 400]);
        $this->act($this->bohdan, 'ready');
        $this->configure(500);
        $guest = new HttpClient(getenv('BOHDAN_TOKEN'), 'http://peer:8000');
        $response = $guest->request('GET', '/items/holdem-one');
        self::assertSame(200, $response->status);
        $actions = $response->data['engine']['data']['actions'];
        self::assertContains('leave', $actions);
        self::assertNotContains('ready', $actions);
        self::assertSame(409, $guest->request('POST', '/commands', $this->envelope($guest, 'ready'))->status);
        self::assertSame(0, $guest->request('GET', '/me')->data['balance']['reserved_play']);
        $this->act($guest, 'leave');
        $new = $this->act($guest, 'join', ['seat' => 2, 'buy_in' => 500]);
        self::assertContains('ready', $new->data['engine']['data']['actions']);
        $this->act($this->bohdan, 'ready');
        self::assertSame(1000, $guest->request('GET', '/me')->data['balance']['reserved_play']);
    }

    private function configure(int $minimum): void
    {
        $room = $this->ada->request('GET', '/rooms/mixed');
        $item = $this->ada->request('GET', '/items/holdem-one');
        $spec = new ItemSpec('cards', 'holdem', [
            'buyInChips' => ['min' => $minimum, 'max' => 1000],
            'stackPolicy' => 'individual_buy_in',
            'hands' => 1,
        ]);
        $response = $this->ada->request('POST', '/commands', [
            'id' => 'minimum-' . $minimum,
            'kind' => 'configure-item',
            'target' => 'holdem-one',
            'roomRevision' => $room->data['revision'],
            'itemRevision' => $item->data['revision'],
            'arguments' => ['spec' => $spec->toArray()],
        ]);
        self::assertSame(200, $response->status, json_encode($response->data));
    }
}
