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

The default command checks paired payouts only. It does not certify the
case inventory, import safety or a complete exercise. The runner also checks
the counting query against zero, one and two postings and unrelated entries.

## Full offline verification

Select the profile independently of the input. The default full profile
covers the historical C1-C4 journal. Use d1 for new runs.

~~~sh
python3 -O scripts/dr/analyze.py --full reports/dr-OLD/events.jsonl
python3 -O scripts/dr/analyze.py --full --profile d1 reports/dr-NEW/events.jsonl
~~~

Both profiles require exactly 24 verified single-asset payouts. The older
profile has 36 results and 12 rejections. The new one has 39 results and
15 rejections. D1-table, D1-match and D1-split must stop at cards twice.
The last case separates the session and match keys across two retained
rows on different tables. A fresh clean import must then recover normally.

The offline command uses only the Python standard library and the journal.
It checks the expected sequence of cases and commands, backup and import
digests, repeated read-only audits and CLI outcomes, admission, crash and
restart boundaries, worker races, transfers, replay and the final state.
The hosted PHP response and its payout_check copy count as one observation.
SQL provides the other. The earlier checksum case records the empty instance,
absence of an import command and rejection. Only the new profile records the
two distinct digests and an explicit rollback observation for a bad import.

The full runner also compares matrix.json with the results, then checks
the original 30 altered copies and eight snapshot controls for the d1 profile
in a temporary directory. Six target the original inconsistencies. Two use
nonzero counts to isolate the comparison with the verified business result.
A complete event alone is insufficient. Require a zero process exit as well. The
validator detects missing or contradictory observations. It cannot
authenticate a fabricated, internally consistent log, inspect omitted
SQL inputs or prove that an unrecorded external effect never occurred.

### Snapshot consistency

Within an exercise a repeated dump digest must identify the same size,
table counts, row digests and logical sequence state. PostgreSQL can change
the physical sequence log counter across restores. It must remain unchanged
within each read-only audit. Different archive bytes may describe the same
database. D1-table and D1-match start from the same clean archive and preserve
the row count, but moving a session and renaming its match must produce
different session digests. D1-split still requires one additional row.

DatabaseDigest hashes a JSON list of row strings. Only empty tables have
the digest of an empty list. After writers stop, the mixed fixture must
have one table for every item in the complete HTTP result. Journal entries
are a subset of player records. Hosted recovery keeps its separate contract.

A successful sequence stage requires an available next number. The marker
posting must fall between the first available number in the boundary dump
and the sequence maximum, inclusive. Other consumers and rollbacks can
leave gaps. The offline check cannot reconstruct unrecorded allocations.

Run the fast snapshot boundary tests with
`python3 -B -O scripts/dr/test_snapshot.py`.
