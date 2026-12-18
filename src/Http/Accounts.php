<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use P5ych0\GameIntegration\Application;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Assets;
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

    public function history(Application $app, PlayerContext $actor, string $player, string $kind): JsonResponse
    {
        if ($actor->player->value !== $player) {
            throw new AccessDeniedHttpException();
        }
        $history = match ($kind) {
            'games' => $app->players->games,
            'balance' => $app->players->balances,
            default => throw new NotFoundHttpException(),
        };

        return new JsonResponse($history->page($actor, new PlayerId($player))->toArray());
    }

    public function withdraw(Request $request, Application $app, PlayerContext $actor): JsonResponse
    {
        $data = $request->validate(['id' => 'required|string', 'chips' => 'required|integer|min:1']);
        $transfer = new TransferRequest(new OperationId($data['id']), $actor->player,
            (new Assets())->whole(new AssetId('CHIP'), (int) $data['chips']), $app->players->provider->id());
        $app->players->funds->withdraw($transfer, $app->players->provider);

        return new JsonResponse($app->players->worker->dispatch($transfer->id)->toArray());
    }
}
