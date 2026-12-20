<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\History\GameScore;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;

final readonly class HostedFixture
{
    private Scenario $scenario;
    private PlayerContext $left;
    private PlayerContext $right;

    public function __construct(private Application $app)
    {
        $this->scenario = new Scenario($app);
        $this->left = new PlayerContext(new PlayerId('1003'), 'left');
        $this->right = new PlayerContext(new PlayerId('1004'), 'right');
    }

    public function run(string $mode): array
    {
        return match ($mode) {
            'hosted-seed' => $this->seed(),
            'owner' => $this->owner(),
            'hosted-seat' => $this->seat(),
            'hosted-payout' => $this->payout(),
            'hosted-corrupt' => $this->corruptScore(),
            default => throw new FixtureFailure('Unknown hosted fixture operation'),
        };
    }

    private function seed(): array
    {
        $s = $this->scenario;
        $s->seed(0);
        $s->add('dr-pending');
        $s->add('dr-empty');
        $s->open();
        $s->player($this->left, 'Claire', 1500);
        $s->player($this->right, 'Daniel', 1500);
        $s->act('dr-pending', $this->left, 'join', ['seat' => 2]);
        $s->act('dr-pending', $this->right, 'join', ['seat' => 5]);
        $s->act('dr-pending', $this->left, 'ready');
        $s->act('dr-pending', $this->right, 'ready');
        $s->act('dr-pending', $s->first, 'start');
        $result = $s->act('dr-pending', $this->left, 'act', ['action' => 'fold', 'arguments' => []]);
        $id = $result['engine']['data']['match_id'];
        remember('hosted', ['pending' => $id]);

        return $this->owner();
    }

    private function owner(): array
    {
        $id = recall('hosted')['pending'];
        check($this->app->cards->runtime->jobs->pending() === [$id], 'Missing pending settlement');
        $db = $this->app->unit->connection();
        check($db->query("SELECT owner_id FROM game_tables WHERE id = 'table-dr-pending'")->fetchColumn() === '1001'
            && $db->query("SELECT count(*) FROM player_history WHERE player_id = '1001'")->fetchColumn() === 0
            && $db->query("SELECT count(*) FROM work_schedule WHERE subject = 'table-dr-empty'")->fetchColumn() === 0,
            'Expected an unseated owner and an idle table');

        return ['pending' => $id, 'pending_complete' => false];
    }

    private function payout(): array
    {
        $id = recall('hosted')['pending'];
        $store = $this->app->players->store;
        $postings = $receipts = 0;
        foreach ($store->scan(RecordKind::Journal) as $record) {
            $entry = $record['entry'];
            $links = $entry['correlations'];
            if ($entry['type'] === 'settlement' && $links['match_id'] === $id
                && $links['engine_id'] === 'cards' && $links['instance_id'] === 'table-dr-pending') {
                ++$postings;
            }
        }
        foreach ($store->scan(RecordKind::Settlement) as $record) {
            $engine = $record['result']['engine'];
            if ($record['result']['match_id'] === $id
                && $engine['engine_id'] === 'cards' && $engine['instance_id'] === 'table-dr-pending') {
                ++$receipts;
            }
        }
        $job = $this->app->cards->runtime->jobs->get($id);
        $jobs = (int) ($job['complete'] && $job['table_id'] === 'table-dr-pending' && $job['item_id'] === 'dr-pending');
        $s = $this->scenario;
        $balances = [];
        foreach ([$this->left, $this->right] as $player) {
            $balance = $s->balance($player);
            $balances[] = [$balance->available->units, $balance->reservedForPlay->units];
        }
        check($balances === [[2990, 0], [3010, 0]], 'Unexpected guest balances');

        return ['match_id' => $id] + compact('postings', 'receipts', 'jobs', 'balances');
    }

    private function seat(): array
    {
        $viewer = $this->app->players->access->current($this->left);
        $views = $this->app->lobby->views;
        $found = false;
        foreach ($views->search($viewer) as $item) {
            if ($item->engine->id->value === 'table-dr-empty') {
                $found = true;
            }
        }
        $view = $views->item(new ItemId('dr-empty'), $viewer);
        check($found && $view->engine->data['occupied'] === 0 && in_array('join', $view->engine->data['actions'], true),
            'Restored empty table unavailable');
        $this->scenario->act('dr-empty', $this->left, 'join', ['seat' => 2]);
        $table = $this->app->cards->runtime->store->find('table-dr-empty');
        check(count($table->seats()) === 1 && $table->seat('1003') !== null, 'First seat failed');

        return ['listed' => $found, 'occupied' => count($table->seats())];
    }

    private function corruptScore(): array
    {
        $id = recall('fixture')['paid'];
        $store = $this->app->players->store;
        foreach ($store->scan(RecordKind::Game) as $key => $game) {
            if ($game['start']['match_id'] === $id && $game['start']['player_id'] === '1001') {
                $game['finish']['scores'][] = (new GameScore('round', 'extra-review-score', 7))->toArray();
                $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $key, $game));

                return ['match_id' => $id];
            }
        }
        throw new FixtureFailure('Missing historical match');
    }
}
