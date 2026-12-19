<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Http\JsonResponse;
use P5ych0\GameIntegration\Application;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class Accounts
{
    public function me(Application $app, PlayerContext $actor): JsonResponse
    {
        return new JsonResponse(['player_id' => $actor->player->value, 'controller_id' => $actor->controllerId,
            'balance' => $app->players->funds->balance($actor->player, new AssetId('CHIP'))->toArray()]);
    }

    public function history(Application $app, PlayerContext $actor, HistoryRequest $request, string $player, string $kind): JsonResponse
    {
        if ($actor->player->value !== $player) {
            throw new AccessDeniedHttpException();
        }
        $history = match ($kind) {
            'games' => $app->players->games,
            'balance' => $app->players->balances,
            default => throw new NotFoundHttpException(),
        };

        return new JsonResponse($history->page($actor, new PlayerId($player), $request->filters())->toArray());
    }

    public function withdraw(Application $app, PlayerContext $actor, WithdrawalRequest $request): JsonResponse
    {
        $players = $app->players;
        $transfer = new TransferRequest(new OperationId($request->validated('id')), $actor->player, $request->amount(), $players->provider->id());
        $app->unit->run(function () use ($players, $actor, $transfer): void {
            $players->funds->withdraw($transfer, $players->provider);
            // Pin authority on replays too, after the account and operation locks.
            $players->access->requireCurrent($players->access->current($actor));
        });
        $receipt = $players->worker->dispatch($transfer->id);
        $players->profiles->get($actor->player)->requireActive();

        return new JsonResponse($receipt->toArray());
    }
}
