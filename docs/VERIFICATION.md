# Octane verification on 19 December 2026

Two isolated Docker Compose runs used the same working trees. One ran the
standard user image. The other added PCOV 1.0.12 using the sibling CardGames
coverage Dockerfile. Direct Compose commands ran the prepare, HTTP, restart, background,
report and cleanup stages of `scripts/check.sh`. The host published no ports.

| Check | Observed result per run |
| --- | --- |
| Base image | `p5ych0/php-cli:8.5.11-zts-alpine-20260930` |
| PHP / Swoole | 8.5.11 / 6.2.3 |
| Laravel / Octane | 13.48.0 / 2.28.0 |
| Database | Fresh, guarded PostgreSQL 17 |
| Servers | Two Swoole servers, one HTTP worker each, `enable_coroutine=false` |
| Build | Strict Composer validation, locked install, platform and lint passed |
| Code rules | 53 PHP files, zero violations, all 20 mutations rejected |
| PHPUnit | 25 tests, 669 assertions, zero failures, errors or skips |
| Worker reuse | 60 requests alternating three identities on one worker PID |
| Isolation | 60 distinct request scopes and database backends, no remaining transaction |
| Race | Two simultaneous HTTP seat claims, one success, one conflict, one reserve |
| Restart | Both worker identities changed, matching authorized views, exact state and RNG, successful next move |

`ReadPageTest` checks keyset discovery, hidden rooms, personal history filters
and continuation across servers. It also checks that a seated owner cannot
refund exposed Holdem hands or bypass catalogue quotas. `WorkerScopeTest`
covers failed requests, boolean coercion, overflow, invalid room ranges and command envelopes,
controller identity and safe retries. `GameFlowTest`, `AccessTest` and
`ConcurrencyTest` exercise exact settlement, withdrawal, replay, two tables,
private hands, controller replacement, blocked profiles, other engines and
simultaneous requests. After a guest joins a private table on the peer,
`AccessTest` revokes the invitation through HTTP and runs the maintenance
job directly. Both servers hide the listing and reject the saved join command
and private view. The owner sees the released seat. `RestartProbe` compares state after both real server
containers restart. Its private comparison data remains in the disposable
volume, separate from the exported reports.

## Unattended recovery

`BuyInActionsTest` changes the minimum through HTTP, checks the peer's
actions and verifies a new entry with exactly one funded hold. A blocked
guest removes start from the owner's HTTP view before a maintenance pass.

After the standard PHPUnit run, `BackgroundProbe` adds a second match to
the restart fixture, ends it, submits a withdrawal and saves a statement
cursor beyond the game completion time. The first match remains active.
The probe also seats two private guests and creates an undispatched withdrawal.
The runner restarts both HTTP servers before starting the polling process.
The probe observes the following effects without invoking maintenance,
settlement or transfer dispatch for the queued work.

- The first withdrawal and the delayed payout follow the cursor exactly
  once. The statement and account both show 1590 available units and
  1200 reserved for the first match. Game history keeps its finish time.
- Both a revoked and an expired guest lose their seats. A waiting reservation
  created with a clock 601 seconds behind expires automatically. Despite the
  earlier timestamp, the statement orders its hold after the settlement.
- The fake remote withdrawal succeeds while the local receipt is pending.
  A second background process reconciles the status after the 30-second
  retry interval. Two attempts produce one effect.
- A temporary block disconnects a seated player. The active Holdem match
  pauses after the real 120-second timeout. Its reserved funds stay intact.
  Reactivation and HTTP reconnect resume the same match. Journal reconstruction
  succeeds.

`background.json` records these results and both process identities.
The probes run outside PHPUnit and are excluded from the 25-test count.

## Reports

The standard and instrumented reports are in `reports/run-gss19octfinal` and
`reports/run-gss19octpcov`. Both have JUnit, runtime, worker-reuse and restart
evidence. The latter also contains per-worker PCOV data and `coverage.json`.
Combined HTTP and background reports covered 156 of 158 executable lines
(98.73%) across all 15 host PHP files under `src`. Both uncovered lines
are in the HTTP identifier validator. The worker exception path was
exercised by a deliberately absent table in the disposable schedule.
This raw worker measure excludes routes, bootstrap,
configuration, dependencies, tests and scripts. Package and PostgreSQL
coverage are collected separately by PHPUnit. None of these figures measures
branch coverage or establishes production readiness.

The integration suite exercises real Swoole coroutine ownership separately.
HTTP coroutines remain disabled. Authentication, payment and auxiliary engines
are local fixtures. Remote CI records the checked revisions in
`reports/revisions.txt`. No remote workflow was triggered for this local run.

## Stability scenarios

The HTTP tests check exact byte boundaries, whitespace, provider lookup,
an odd accounting-unit withdrawal, mutually exclusive denominations and
withdrawal replays after a status change. Pausing and reopening a room
updates available actions on both servers. A separate PHPUnit case kills
a child after it claims work and explicitly advances only the test lease.
Two real withdrawal intents survive the crash and an unrelated malformed
job without a duplicate posting. The autonomous restart probe uses a
128-byte UTF-8 ID and observes successful delivery despite a deliberately
broken maintenance job. See [worker measurements](WORKERS.md).
