<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Auth;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

/** Test-only bearer credentials are generated per isolated Compose run. */
final readonly class FixtureAuthentication
{
    public function authenticate(Request $request): PlayerContext
    {
        $token = $request->bearerToken();
        $identities = ['ADA_TOKEN' => ['1001', 'device-one'], 'BOHDAN_TOKEN' => ['1002', 'device-two'],
            'SPECTATOR_TOKEN' => ['1003', 'spectator'], 'REPLACEMENT_TOKEN' => ['1001', 'replacement']];
        foreach ($identities as $name => [$player, $controller]) {
            $expected = getenv($name);
            if (is_string($token) && is_string($expected) && $expected !== '' && hash_equals($expected, $token)) {
                return new PlayerContext(new PlayerId($player), $controller);
            }
        }

        throw new AuthenticationException('Unauthenticated.');
    }
}
