# Octane host engineering rules

- Enforce the 300-line PHP file and 40-line function budgets, explicit imports, typed APIs and strict-comparison checks. Never suppress findings or pack statements.
- This host is an explicit exception to core package independence: cross-package adapters belong here, not in GameLobby, GamePlayer or CardGames core.
- Construct Application, database connections, transaction owners and authenticated contexts per request/job. Never bind them as Octane singletons or share mutable state between coroutines.
- Preserve one unit of work for every related write. Use nested savepoints without committing the caller. Acquire locks in the documented order; provider I/O runs after the outer commit through the outbox.
- Authentication comes from the host. Recheck current profile/room/controller authorization before exposing a stored response. Checkpoints, RNG state and provider secrets are private.
- Run tests only through the guarded, disposable Compose database. The baseline schema initializes a proven empty database; do not introduce migrations or accept a production DSN.
- Check real process races, rollback fault points, exact-unit conservation, duplicate commands, recovery, private projections and live coroutine ownership. PCOV is line coverage, not proof of deployed Octane compatibility.
- Keep examples and verification reports in English. Do not change release versions, commit, push or publish for this task.

- Keep this host local and disposable. Bind authenticated contexts, PDO and the integration application with request scope. Never expose test administration on a public interface.
- Apply the same checker to src, bootstrap, config, routes, public, tests and scripts; third-party vendor code is not modified.
