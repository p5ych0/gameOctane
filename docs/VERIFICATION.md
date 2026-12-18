# Real Octane verification - 2026-12-18

Executed `CARDDECK_SOURCE=/home/ck/Work/bonus-manager/packages/p5ych0/carddeck bash scripts/check.sh` against clean source copies. The final run passed and removed its disposable infrastructure. Re-run the command to deploy and verify again; no public server is left running.

| Check | Observed result |
| --- | --- |
| User image | `p5ych0/php-cli:8.5.11-zts-alpine-20260930` |
| PHP / Swoole | 8.5.11 / 6.2.3 |
| Laravel / Octane | 13.48.0 / 2.28.0 |
| Database | Isolated PostgreSQL 17, no published ports |
| HTTP topology | Two actual Swoole servers, one HTTP worker each |
| HTTP coroutine setting | Octane default `enable_coroutine=false` |
| Composer | Strict validation, clean locked install and platform checks passed |
| PHP quality | Lint and 33 checked PHP files, zero violations; all 20 checker mutations rejected |
| Real HTTP suite | 9 tests, 428 assertions, zero failures/errors/skips |
| Same-worker reuse | 60 requests, 3 alternating authenticated players, one worker identity/PID |
| Request isolation | 60 distinct request scopes and 60 distinct PostgreSQL backends; no leftover active transaction |
| Concurrency | Simultaneous HTTP seat claims to separate workers yield one accepted command and one conflict; one reserve |
| Restart | Container restarted; worker identity changed; exact saved private state/RNG and authorized view unchanged; next legal move succeeded |

Final local artifacts: `../reports/run-1oig5a8q/junit.xml`, `runtime.json`, `worker-reuse.json`, `restart.json` and `server.log`. The log includes expected domain refusals from negative tests; those requests return the asserted conflict/authorization status. No fixture bearer credentials or private checkpoint contents are copied into these reports.

`tests/WorkerScopeTest.php` covers context spoofing, anonymous/foreign-history refusal, rollback/error isolation and malformed command/amount validation. `tests/GameFlowTest.php` covers actual Holdem, 1495/1505-chip payouts, duplicate settlement/withdrawal, a new match at the same table, stale commands, two independent tables, authorized hands and controller replacement. `tests/AccessTest.php` checks private-room and blocked-participant rules and independent slot/roulette reference adapters. `tests/ConcurrencyTest.php` exercises the HTTP seat race. `tests/Support/RestartProbe.php` runs the restart check outside PHPUnit after the server container actually restarts.

The successful previous run had 8 tests/420 assertions. The final run additionally tests malformed commands, negative revisions, fractional withdrawal rejection and valid integer-string input; only the final result above is used as current evidence.

The four core/integration PCOV reports remain separate. No server coverage percentage is inferred from client-process tests. This verifies the tested local deployment and bindings, not production authentication, real providers, load capacity, all Octane backends or enabling concurrent HTTP coroutines. Swoole coroutine ownership is separately exercised by the PostgreSQL integration suite.

No migration, existing version change, commit or publication was performed.

## Installed-directory verification

After guarded installation, `bash scripts/check.sh` was also executed directly
from `/home/ck/Work/gameOctane` with no source-path overrides and no host vendor
directory. It passed all 9 tests / 428 assertions, the quality gates and the real
server-restart probe. Artifacts from this confirmation are in
`../reports/run-pGZVtckm/` (`junit.xml`, `runtime.json`, `worker-reuse.json`,
`restart.json`, `server.log` and `runner.log`). Its disposable infrastructure was
removed by the runner. The checked source files were hash-verified after install.
