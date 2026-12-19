<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Http\JsonResponse;
use P5ych0\GameIntegration\Application;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final readonly class Views
{
    public function health(): JsonResponse
    {
        return new JsonResponse(['ready' => true]);
    }

    public function listings(Application $app, PlayerContext $actor, ListingRequest $request): JsonResponse
    {
        $views = $app->lobby->views->search($app->players->access->current($actor), $request->filters(), $request->afterId(), $request->limit());

        return new JsonResponse(['items' => array_map(static fn (PlacementView $view): array => $view->toArray(), $views)]);
    }

    public function item(Application $app, PlayerContext $actor, string $id): JsonResponse
    {
        return new JsonResponse($app->lobby->views->item(new ItemId($id), $app->players->access->current($actor))->toArray());
    }

    public function room(Application $app, PlayerContext $actor, string $id): JsonResponse
    {
        return new JsonResponse($app->lobby->views->room(new RoomId($id), $app->players->access->current($actor))->toArray());
    }
}
