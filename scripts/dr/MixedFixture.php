<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools\Recovery;

use Composer\InstalledVersions;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferRequest;

/** No initialization, truncation or repair. Only domain operations on a fresh guarded baseline. */
final readonly class MixedFixture
{
    public const string CREDIT = 'dr-topup';
    public const string DEBIT = 'dr-withdrawal';
    public const int CREDIT_UNITS = 70;
    public const int DEBIT_UNITS = 50;
    public const array ITEMS = ['dr-active', 'dr-paused', 'dr-paid', 'dr-pending', 'dr-waiting'];
    private const int START_CHIPS = 5000;
    private const int LIVE_CLOCK_OFFSET = 21600;
    private const int OLD_CLOCK_OFFSET = -7200;

    public function __construct(private Application $app)
    {
    }

    public function seed(bool $paid): void
    {
        $db = $this->app->unit->connection();
        check($db->query('SELECT NOT EXISTS (SELECT FROM player_records) AND NOT EXISTS (SELECT FROM game_tables)
            AND NOT EXISTS (SELECT FROM catalog_records) AND NOT EXISTS (SELECT FROM provider_remote)
            AND NOT is_called FROM history_sequence')->fetchColumn(), 'Fixture requires an empty database');
        $s = new Scenario($this->app);
        $s->seed(self::START_CHIPS);
        $this->tables($s);
        $this->priorMatch($s, 'dr-paid', true);
        $this->priorMatch($s, 'dr-pending', $paid);
        $this->pause();
        $s->start('dr-active');
        $s->act('dr-active', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $this->waiting();

        $players = $this->app->players;
        $request = new TransferRequest(new OperationId(self::CREDIT), $s->first->player,
            new Amount(new AssetId('CHIP'), self::CREDIT_UNITS), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        $s->withdraw($s->second, intdiv(self::DEBIT_UNITS, 2), self::DEBIT);
    }

    private function tables(Scenario $s): void
    {
        $policy = json_decode(file_get_contents(InstalledVersions::getInstallPath('p5ych0/gamelobby')
            . '/examples/mixed.json'), true, 64, JSON_THROW_ON_ERROR);
        $policy['id'] = 'recovery';
        $policy['maxItems'] = count(self::ITEMS);
        $policy['engines']['cards']['maxItems'] = count(self::ITEMS);
        $lobby = $this->app->lobby;
        $actor = $this->app->players->access->current($s->first);
        $lobby->rooms->create(new RoomId('recovery'), new LobbyId('demo-lobby'), 'Recovery', $lobby->policies->parse($policy), $actor);
        foreach (self::ITEMS as $item) {
            $s->add($item, roomId: 'recovery');
        }
        $s->open('recovery');
    }

    /** Direct settlement is confined to creating already historical results before the dump. */
    private function priorMatch(Scenario $s, string $item, bool $paid): void
    {
        $match = $s->start($item)['engine']['data']['match_id'];
        $s->act($item, $s->first, 'act', ['action' => 'fold', 'arguments' => []]);
        if ($paid) {
            $this->app->settlements->run($match);
        }
    }

    private function at(int $offset): Scenario
    {
        return new Scenario(new Application((new Connection())->open(), new Clock(time() + $offset)));
    }

    private function pause(): void
    {
        $s = $this->at(self::OLD_CLOCK_OFFSET);
        $s->start('dr-paused');
        $s->act('dr-paused', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $s->act('dr-paused', $s->second, 'disconnect');
        $catalog = new CatalogRepository(new PgCatalogStore($this->app->unit));
        (new TableMaintenance($this->app->cards->runtime, $catalog))->expire(new ItemId('dr-paused'));
    }

    /** Separate synthetic clocks keep both sides of the 600-second hold boundary across repeated restores. */
    private function waiting(): void
    {
        $live = $this->at(self::LIVE_CLOCK_OFFSET);
        $live->act('dr-waiting', $live->second, 'join', ['seat' => 5]);
        $old = $this->at(self::OLD_CLOCK_OFFSET);
        $old->act('dr-waiting', $old->first, 'join', ['seat' => 2]);
    }
}
