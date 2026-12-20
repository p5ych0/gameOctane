# Disposable disaster recovery exercise

From the GameOctane directory on Linux, use the sibling checkouts listed in the
README. Run as a non-root Docker Compose user with Python 3.10 or newer, GNU
stat and a writable parent directory on persistent storage. No Python packages,
payment endpoints, credentials, database parameters or input dumps are needed.

~~~sh
python3 scripts/dr/run.py
~~~

This is a separate long-running test group. Allow several minutes. The ordinary
integration PHPUnit suite runs the short restore regressions. The runner ignores
source overrides, generates a project identity and ephemeral test credentials,
and initializes only an empty guarded PostgreSQL service. The isolated workspace
uses the same dependencies for the integration CLI and Octane. No port is published.
Only synthetic data and the demo provider are used.

## Recovery boundary

1. Run the healthy control on the source database. With writers stopped, record
   an offline checkpoint before processing, export a custom pg_dump to a private
   temporary directory outside the container and verify both SHA-256 and archive
   readability. Save only digests of private engine state and random streams.
2. Check the project label, run guard and absence of old client sessions.
   Remove only the project's tmpfs database service. Require a new system
   identifier and empty schema. Restore in a single transaction. Never run
   prepare or initialize over an import. The paid control gets a new empty
   database of its own.
3. Compare all 15 table digests and the allocator. Only PostgreSQL's internal
   log_cnt may differ between instances. Run every stage and the stock CLI
   twice, checking transaction state and unchanged digests including log_cnt.
   Fail closed on unexpected results. A deliberately rejected case must fail at
   its expected boundary and leave the host and workers offline.
4. Start Octane, verify private views, play the legal next action and let the
   stock worker find due work. Before a two-worker race a test session holds a
   table lock until two distinct backends are waiting in the claim statement.
   Release it and count claims separately from committed effects. Check bounded
   queue progress, restart each worker, replay HTTP commands and compare the
   result to the control. Stop writers and rerun the offline checks.

The first lease run uses real time. Other tests create overdue holds with
synthetic clocks, force an expired lease, prime the retry counter or advance
expiry after a crash. Waiting is bounded to 5 seconds for shutdown quiescence
and maintenance, 10 for process identities, 25 for barriers, 40 for the live
lease, 90 for draining, 180 per Compose command and 600 for preparation.
The crash cases use test-only triggers and the optional post-handler observer.
They stop a process after claim, at deferred commit, or before the observer
returns after commit. A sleeping marked database backend may also need to be
terminated after SIGKILL. Job completion and the payout share one transaction.
No acknowledgement step or change to the worker polling interval is required.

Two fake provider outcomes are retained separately from the older local
snapshot. Only those remote records are reattached after import. A subsequent
status reconciliation must perform zero sends. A snapshot preceding the first
attempt instead needs two idempotent sends, one per operation. The counter
includes conflicts. In both branches each operation has one effect. A separate
outage case has no saved remote effects.

## Interpreting evidence

The runner prints a unique reports/dr-* path. Require exit zero, the final
complete event in events.jsonl and the complete matrix.json. Commands record
exit codes and elapsed milliseconds without server responses, SQL parameters,
raw dumps or private session payloads. A test failure stops the exercise and
cleans up its project. Investigate the first failing boundary and rerun from a
known good source. Never continue writing to a rejected database.

Times use a monotonic clock. Restore intervals start before the old database
is removed. They include instance checks, offline audits, process starts and
observation overhead. HTTP readiness includes authenticated reads. Functional
readiness includes the first successful command. Drained time includes deferred
payments and expired-seat cleanup. The control has no outage. One acknowledged
marker written after the dump is deliberately lost. Reconcile external receipts
by original ID before retrying any real operation. Logical dumps without WAL
archiving and point-in-time recovery provide no zero-loss guarantee. These are
local verification measurements only.

## Hosted recovery and measured payouts

The matrix contains the original control, 22 mixed recoveries and seven
expected rejections. Five more inconsistent dumps must fail before writers
start. They omit the unseated owner's profile, an empty table, its catalogue
item or its placement, or add a score to both history representations while
leaving the plan unchanged. A separate clean hosted import races two workers
on the guests' payout, checks their exact balances and admits the first
player at the previously empty table. This case uses the domain API directly
and has no HTTP readiness measurement.

The journal observation is scoped to the original card match, table and
settlement entry type. The runner pins the match before starting workers and
records committed entries, receipts, completed jobs and lease acquisitions
separately. One posting is expected only for this single-asset fixture.
Provider attempts and durable effects are checked independently. PHP also
counts the target in its full reconciliation. Earlier payout events without
a source were populated with a constant and cannot establish the count.

Run the independent payout checker on a completed log from the checkout.

~~~sh
python3 scripts/dr/analyze.py reports/dr-EXAMPLE/events.jsonl
~~~

Expect 24 paired measurements and 12 rejections from a full run. This
checker covers payout evidence. Also require a successful runner exit,
36 matrix rows and the final completion event. The regular suite and DR
runner exercise the counting query against synthetic PostgreSQL rows with
zero, one and two matching postings and unrelated entries.
