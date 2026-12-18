<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Providers;

use Illuminate\Contracts\Foundation\Application as Container;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameOctane\Auth\FixtureAuthentication;
use P5ych0\GameOctane\Runtime\RequestScope;
use P5ych0\GameOctane\Runtime\WorkerIdentity;
use P5ych0\GamePlayer\Profile\PlayerContext;

final class GameServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Application::class, static fn (): Application => new Application((new Connection())->open()));
        $this->app->scoped(RequestScope::class);
        $this->app->scoped(PlayerContext::class, static fn (Container $app): PlayerContext =>
            (new FixtureAuthentication())->authenticate($app->make(Request::class)));
        $this->app->singleton(WorkerIdentity::class);
    }

    public function boot(): void
    {
        // Only immutable worker metadata is shared; no request, PDO or game state is warmed.
        $this->app->make(WorkerIdentity::class);
    }
}
