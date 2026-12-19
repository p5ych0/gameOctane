# GameOctane

## Engineering rules

- Inspect the working tree first. Preserve unrelated work and stay within the
  requested repositories. Reuse existing contracts and cohesive implementations.
  Validate input at the boundary. Keep adapters, business rules, persistence
  and serialization separate. Remove dead code and unused imports from changes.
  Name domain constants. Explain non-obvious constraints in comments.
  Never swallow errors.
- Use PSR-12, `declare(strict_types=1)`, typed parameters, returns and properties,
  strict comparisons and explicit `use` imports, including exceptions and attributes.
  Mark scalar secrets with `#[SensitiveParameter]` on contracts and implementations.
  Keep credentials and private state out of logs, examples and test artifacts.
- Limit each PHP file to 300 physical lines and each function, method or closure
  to 40, including declaration and closing lines. Include tests and scripts.
  Never pack statements, split code into arbitrary fragments, raise limits or
  suppress findings. Recheck after formatting. Extend the mutation tests in
  `scripts/check-rules.php` when changing a rule in `scripts/rules.php`.
- Use instance services with explicit dependencies for mutable work. Static
  helpers may perform pure calculations or construct values. No mutable static
  properties, function-local statics, globals or mutable state shared across
  requests, jobs, sessions or Swoole coroutines.
- Write repository documentation, reports and examples in English. Preserve
  versions. Do not add migrations or compatibility paths for old snapshots.
- Group related writes in one transaction. Nested services join the caller's
  transaction and never commit it. Follow the documented lock order. Never
  suspend a coroutine or call a provider inside a transaction.
  Schedule notifications after the outer commit. Enqueue durable external work
  in the same transaction via an outbox.

## Local Laravel Octane host

- Keep this disposable host and its test administration private. The host may
  compose packages through the integration layer. Keep Laravel dependencies out
  of the libraries. Apply the checker to src, bootstrap, config, routes, public,
  tests and scripts. Leave third-party code alone.
- Validate HTTP input in FormRequest classes before dispatch. Reject malformed
  integers, out-of-range page sizes and invalid cursors. Keep controllers thin.
  Derive identity from host authentication. Recheck profile, room or session
  access and controller permissions before returning a stored response.
  Never expose private checkpoints, random state or provider secrets.
- Scope the integration application, PDO connection, transaction owner and
  authenticated context to each request or job. No Octane singleton may retain
  them. Use nested savepoints. Exercise concurrent requests, duplicate commands,
  rollback, exact balances, private projections and cross-worker recovery.
- Use only the guarded disposable Compose database. Initialize the baseline
  schema only after proving the database is empty. Never use an external DSN.
  Keep test tokens ephemeral and isolate concurrent runs.

## Verification and publication

- Reproduce defects before fixing them. Check the test expectation against the
  contract. Cover valid, invalid and boundary cases in PHPUnit. Show that the
  regression fails before the fix and passes afterwards. Never delete, skip or
  weaken tests to obtain a passing result.
- Use Docker Compose for PHP, Composer, examples and tests. Use the repository's
  configured `p5ych0/php-cli` image and its PCOV derivative for coverage.
  From this directory run `bash scripts/check.sh` for the full two-server
  HTTP suite. Check worker reuse, concurrent requests, restart of both servers,
  exact restored state and random stream, and the next legal command.
- For worker coverage, first build the default PCOV image with the CardGames
  coverage script. Run `PHP_IMAGE=cardgames-coverage:local bash scripts/check.sh`
  here. Verify `coverage.json` covers host src across the four worker identities.
  Inspect the current run's runtime, JUnit and restart reports in `reports/`.
  Report actual Swoole and coroutine settings. Do not count repeated HTTP tests
  twice. Fiber tests alone cannot verify Octane behavior.
- For performance changes compare equivalent results on the same data, image
  and workload before and after. Record sample sizes, timings and peak memory.
- Report the tested revision or local changes, commands, test and assertion counts,
  failures, skips, PCOV line coverage and any unverified conditions. Distinguish
  line coverage from branch coverage and local checks from deployment evidence.
- Review the full diff independently against the original requirements before
  delivery. Search for the same defect in related paths, verify fixes and repeat
  affected checks after changes. Use a separate reviewer when authorized.
- Check the working tree again. Commit only work within scope. Push only on
  explicit user instruction. Authorization to publish code does not authorize
  version changes, tags or releases. After pushing, verify the remote commit
  and CI results for that exact revision.
