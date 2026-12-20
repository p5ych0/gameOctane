[![CI](https://github.com/p5ych0/gameOctane/actions/workflows/ci.yml/badge.svg)](https://github.com/p5ych0/gameOctane/actions/workflows/ci.yml)

# Game Octane verification host

A real Laravel Octane/Swoole HTTP host for the CardGames, GamePlayer and GameLobby packages. It verifies request ownership, persistence and financial operations with a disposable PostgreSQL database. It is a local verification application, not a production authentication or payment service.

## Requirements and layout

- Docker Engine and Docker Compose with health-check support; Bash on the host.
- The default image is `p5ych0/php-cli:8.5.11-zts-alpine-20260930` with PHP 8.5, Swoole, PDO PostgreSQL and the extensions required by Composer. HTTP tests also require curl.
- Sibling working copies: `../cardgames`, `../gamePlayer`, `../gameLobby` (including its integration root), and `../bonus-manager/packages/p5ych0/carddeck`.
- Dependency versions are pinned in this host's `composer.lock`. Existing package and protocol versions are unchanged.

For a fresh workspace (choose an empty directory):

```bash
git clone https://github.com/p5ych0/cardgames.git
git clone https://github.com/p5ych0/gamePlayer.git
git clone https://github.com/p5ych0/gameLobby.git
git clone https://github.com/p5ych0/gameOctane.git
git clone https://github.com/p5ych0/carddeck.git bonus-manager/packages/p5ych0/carddeck
cd gameOctane
```

The GitHub Actions workflow creates this same layout and runs the HTTP and restart checks.

Run from this directory:

```bash
bash scripts/check.sh
```

For a different local CardDeck location:

```bash
CARDDECK_SOURCE=/absolute/path/to/carddeck bash scripts/check.sh
```

`PHP_IMAGE`, `CARDGAMES_SOURCE`, `GAMEPLAYER_SOURCE` and `GAMELOBBY_SOURCE` can also override local sources. The runner installs clean copies, validates Composer/platform requirements, runs lint, the 300/40 budget/import/state checks, checker mutation controls and PHPUnit, then restarts both servers and verifies recovery. No host PHP or local vendor tree is required.

Each run creates a unique Compose project, an empty guarded PostgreSQL database and random fixture credentials. Two independent Octane servers run one HTTP worker each. There are no published host ports. The application and tests run as the caller's non-root UID. Source mounts are read-only. The baseline SQL schema initializes only the disposable empty database; no migrations are used. The exit trap removes this run's containers, network and volume and retains only diagnostic reports under `reports/run-*`.

## Request and worker ownership

`src/Providers/GameServiceProvider.php::register` binds the integration `Application`, PDO connection, `PlayerContext` and request marker with Laravel request scope. Controllers use method injection. A worker must never retain a player's session, connection, controller or private game view in a singleton. The only host singleton is an immutable, non-user-specific worker identity used to prove process reuse.

The host retains Octane's default Swoole HTTP setting `enable_coroutine=false`. The suite tests reuse within one worker and simultaneous HTTP requests to two independent servers sharing PostgreSQL. Separate integration tests exercise real Swoole coroutine ownership guards. This is not evidence for enabling concurrent HTTP coroutines in an arbitrary deployment.

`src/Auth/FixtureAuthentication.php::authenticate` maps per-run bearer credentials to server-selected player/controller identities. Client-supplied player IDs do not authenticate a request. These credentials are test fixtures; a production host must supply its own authentication and controller lifecycle. No reset/seed/administrative endpoint is exposed.

## HTTP surface

All endpoints except `/health` require a fixture bearer token. Tests in `tests/Support/GameRequests.php::envelope` build complete revision-bound commands from current authorized projections.

| Method and path | Result |
| --- | --- |
| `GET /health` | Readiness |
| `GET /me` | Current verified player and own balance |
| `GET /items` | Page of visible public placements |
| `GET /items/{id}` | Authorized table or other-engine projection |
| `GET /rooms/{id}` | Authorized room projection |
| `POST /commands` | Typed, revision-bound, idempotent domain command |
| `GET /history/{player}/games` | Own game history |
| `GET /history/{player}/balance` | Own balance history |
| `POST /withdrawals` | Exact CHIP withdrawal using the test provider |

Send exactly one positive integer amount, either `chips` for whole chips
or `units` for accounting units. Two units equal one CHIP. For a remaining
half-chip use `{"id":"last-half","units":1}`. The idempotency key binds
the normalized amount, so `chips=1` and `units=2` represent the same
withdrawal when retried under the same ID. A blocked or closed profile
cannot initiate or replay a withdrawal over HTTP. The trusted worker
continues resolving previously authorized intents.

Use 1 to 128 bytes of printable UTF-8 for command and withdrawal IDs.
The host preserves the submitted bytes through validation. Leading or
trailing whitespace, ASCII controls and oversized identifiers return 422
before an intent or command is created. For example, 64 Cyrillic letters
of two bytes each fit the limit. Retry a withdrawal with its original ID
and amount across servers. A changed amount under the same ID returns 409.
The local demo provider uses the exact operation ID as its reference.
After a lost response the worker checks the durable result and preserves
the hold until the outcome is known.

For `GET /items`, use `limit` (1 to 100, default 20) and `after` (last returned
item ID). Optional filters are `room`, `engine`, `profile`, `available` (0 or 1),
`freeSeats` and the pair `entryAmount` and `entryUnit` (`whole_chips` or
`half_chips`). Keep the same filters between pages. For example,
`GET /items?engine=cards&profile=holdem&limit=1` returns a public placement.
Request the item by ID for an authorized view of the hand and permitted actions.

Refresh `GET /items/{id}` after a room change. The card detail field
`engine.data.actions` reflects the authenticated controller. During a
room pause it omits `join`, `ready`, `unready` and `start` while preserving
permitted exit and play actions. A stale command can still be refused with
409. A stored receipt describes its original result. A fresh item read
shows current authority and terms.

Both personal history routes accept `limit` (1 to 1000, default 50),
`from`, `until`, `type`, `engine`, `match`, `profile` and `asset`. Continue
with both `afterTime` and `afterSequence` from the response's `next.timestamp`
and `next.sequence`. A null `next` ends the traversal. Another player's
cursor never grants access to their data.

The host accepts integers and integer strings for withdrawal amounts and
revisions. Booleans, fractional amounts and values that exceed exact CHIP
precision are rejected. The integration gateway checks the command shape
before passing its fields to typed authorization and dispatch methods.

Inside the isolated network a command request has `id`, `target`, `kind`, `roomRevision`, `itemRevision`, `engineRevision`, `sessionId` and `arguments`. For example, an engine action uses `kind=engine`, `target=holdem-one` and `arguments={"instanceId":"table-holdem-one","action":"join","arguments":{"seat":2,"invite":null}}`. Use the revisions from the current view and a unique command ID; retry an unchanged request with its original ID. The executable tests are the complete examples.

The diagnostics headers contain only worker/request/connection identities and whether a transaction remains active. Snapshots, private hands, RNG state and fixture credentials are excluded from reports. The restart probe's private checkpoint exists only in the temporary volume with mode 0600.

## Evidence and limits

See `docs/VERIFICATION.md` for the observed versions, assertions and saved artifacts. The suite covers three alternating identities, request/connection isolation, validation and rollback after errors, two tables, private hands, controller replacement, inaccessible rooms, a blocked participant, other engine adapters, exact payouts, duplicate withdrawal/commands, an HTTP seat race and restarts of both servers.

For optional server coverage, use a local PCOV image built from the same base
and the sibling CardGames coverage Dockerfile. For example, after the CardGames
coverage gate has built its default image, run the following command here.

```bash
PHP_IMAGE=cardgames-coverage:local bash scripts/check.sh
```

The server starts PCOV before Octane boots. Each HTTP worker saves execution
flags for `src` only. `scripts/coverage.php` merges the background report and the four HTTP identities
from the restart probe and fails for missing reports or absent source files.
The normal image runs the HTTP and restart checks without instrumentation.
Platform capacity, production authentication, real payments and non-default
Octane coroutine settings require separate deployment tests.

## Automatic background work

Run `bash scripts/check.sh` to exercise the complete local setup. The runner
starts the dedicated Compose `worker` service after the HTTP tests finish
resetting their fixtures. The worker is a separate CLI process. Neither
Laravel timers nor a scheduler in a package are required. The HTTP servers
do not own a queue. No endpoint can start a sweep or choose a payment result.

The host claims up to eight due IDs per kind using the PostgreSQL schedule.
Each pass gives maintenance, settlement and delivery a turn. The loop only
sleeps for one second when nothing was due. Each job owns a new application,
guarded PDO connection and transaction scope. The scheduler commits before
any handler runs. The transfer outbox owns provider retries and checks status
after an uncertain result.

A failed job logs its kind and exception class, then backs off independently.
Compose allows three restart attempts after process failure. Monitor the
age of ready work and sustained failure counts. Run `bash scripts/check.sh load`
for the disposable multi-process benchmark. See [worker operations](docs/WORKERS.md)
for deadlines, lease recovery, scaling and measurement limits.

The test runner selects `timeout_after_success` for this service only. The
demo provider records the remote effect and loses the response. The runner
restarts the background process before it checks the provider again.
`reports/background.json` records the outcome. A second test advances an
active Holdem table through a real 120-second disconnect and pause. Account
closure requires resolution of outstanding games. A temporary block leaves
active funds reserved until the game can finish under its rules.

## Statement continuation

Copy both fields of the response cursor into the next request. An example is
`GET /history/1001/balance?limit=20&afterTime=1800000000&afterSequence=42`.
Keep all filters unchanged during traversal. For a statement, sequence
determines the order of committed postings and time bounds filter their
posting timestamps. Timestamps can move backwards. A delayed settlement
keeps the original game completion time in `finished_utc` on the games route.
Games use start time followed by sequence. For a single asset the last
unfiltered movement shows the balance at that posting. A later concurrent
write can change the balance before the next request.

## Disaster recovery

Run the separate [disaster recovery exercise](docs/DISASTER-RECOVERY.md) with `python3 scripts/dr/run.py`. It recreates only its own disposable Compose database.
