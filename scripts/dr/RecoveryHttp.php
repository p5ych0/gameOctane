<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameOctane\Tests\Support\GameRequests;
use P5ych0\GameOctane\Tests\Support\HttpClient;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferOperation;

final readonly class RecoveryHttp
{
    private HttpClient $first;
    private HttpClient $second;

    public function __construct(private FixtureState $state, private array $before)
    {
        $this->first = new HttpClient(getenv('ADA_TOKEN'));
        $this->second = new HttpClient(getenv('BOHDAN_TOKEN'));
    }

    private function request(HttpClient $client, string $path, ?array $body = null): array
    {
        $response = $client->request($body === null ? 'GET' : 'POST', $path, $body);
        check($response->status === 200, 'HTTP ' . $response->status . ' for ' . $path);
        check(($response->headers['x-transaction-active'] ?? null) === 'no', 'Open HTTP transaction');

        return $response->data;
    }

    /** Read-only. The first player already called before the checkpoint. */
    public function ready(): array
    {
        check($this->first->request('GET', '/health')->data === ['ready' => true], 'Host not ready');
        check($this->request($this->first, '/me')['player_id'] === '1001'
            && $this->request($this->second, '/me')['player_id'] === '1002', 'Unexpected authenticated player');
        $active = $this->state->snapshot('dr-active');
        check($active === $this->before['active'] && $this->state->snapshot('dr-paused') === $this->before['paused'],
            'Restored session, revision or RNG changed');
        $first = $this->request($this->first, '/items/dr-active')['engine']['data'];
        $second = $this->request($this->second, '/items/dr-active')['engine']['data'];
        $paused = $this->request($this->second, '/items/dr-paused')['engine']['data'];
        check($paused['status'] === 'paused' && $paused['game']['actions'] === []
            && in_array('reconnect', $paused['actions'], true), 'Paused session was not protected');
        check($first['match_id'] === $active['match_id'] && $first['game']['actions'] === []
            && $second['match_id'] === $active['match_id'] && $second['session_revision'] === $active['session_revision']
            && in_array('fold', array_column($second['game']['actions'], 'id'), true), 'Wrong player or missing legal fold');
        $cards = $first['game']['structured']['own_cards'];
        $other = $second['game']['structured']['own_cards'];
        check(count($cards) === 2 && count($other) === 2 && array_intersect($cards, $other) === [], 'Private views disagree');

        return ['ready' => true, 'turn' => '1002', 'legal' => 'fold', 'private_state_and_rng_equal' => true];
    }

    public function play(): array
    {
        $ready = $this->ready();
        $body = (new GameRequests($this->second))->envelope('act', ['action' => 'fold', 'arguments' => []], 'dr-active');
        $body['id'] = 'dr-active-fold';
        $result = $this->request($this->second, '/commands', $body);
        $data = $result['engine']['data'];
        check($data['status'] === 'settling' && $data['match_id'] === $this->before['active']['match_id']
            && $data['session_revision'] === $this->before['active']['session_revision'] + 1, 'Fold did not end the active match');
        remember('command', ['body' => $body, 'response_sha256' => digest($result)]);

        return $ready + ['settling' => true, 'session_revision' => $data['session_revision']];
    }

    public function replay(): void
    {
        $command = recall('command');
        $response = $this->request($this->second, '/commands', $command['body']);
        check($response['engine']['data']['match_id'] === $this->before['active']['match_id']
            && digest($response) === $command['response_sha256'], 'Repeated command differs from original response');
        $operation = $this->state->app->players->store->read(RecordKind::Transfer, MixedFixture::DEBIT);
        $receipt = $this->request($this->second, '/withdrawals', ['id' => MixedFixture::DEBIT, 'units' => MixedFixture::DEBIT_UNITS]);
        check($receipt === TransferOperation::fromArray($operation)->receipt()->toArray(), 'Withdrawal replay changed the receipt');
    }

    public function tables(): array
    {
        $result = [];
        foreach (MixedFixture::ITEMS as $item) {
            $view = $this->request($this->first, '/items/' . $item);
            $data = $view['engine']['data'];
            $table = $this->state->app->cards->runtime->store->find('table-' . $item);
            $paused = $item === 'dr-paused';
            $players = match ($item) {
                'dr-paused' => ['1001', '1002'],
                'dr-waiting' => ['1002'],
                default => [],
            };
            check($data['status'] === ($paused ? 'paused' : 'waiting') && $data['status'] === $table->status()->value
                && $data['revision'] === $table->revision() && $view['accepting'] === !$paused
                && array_column($data['seats'], 'player_id') === $players, 'Unexpected restored table or seats');
            $result[$item] = ['status' => $data['status'], 'accepting' => $view['accepting'], 'occupied' => count($players)];
        }

        return $result;
    }

    /** Compare every HTTP statement and game row to PostgreSQL, including ordering and all values. */
    public function histories(string $owner, array $balance): array
    {
        $client = $owner === '1001' ? $this->first : $this->second;
        $account = $this->request($client, '/me')['balance'];
        check($account === ['asset_id' => 'CHIP', 'available' => $balance[0], 'reserved_play' => $balance[1],
            'reserved_withdrawal' => $balance[2]], 'HTTP account differs from expected funds');
        $history = [];
        foreach (['games' => 'game', 'balance' => 'journal'] as $page => $kind) {
            $response = $this->request($client, '/history/' . $owner . '/' . $page);
            $order = $kind === 'game' ? 'occurred_at, sequence_no' : 'sequence_no, occurred_at';
            $sql = 'SELECT document FROM player_history WHERE kind = ? AND player_id = ? ORDER BY ' . $order;
            $rows = $this->state->sql->rows($sql, [$kind, $owner]);
            $expected = array_map(static fn (array $row): array => json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR), $rows);
            check($response === ['items' => $expected, 'next' => null], 'HTTP history differs from stored projection');
            $history[$page] = $expected;
        }

        return $history;
    }
}
