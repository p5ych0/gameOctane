# Scheduled work and recovery

## Operation

The host uses one PostgreSQL database for game state and the durable work
schedule. The integration schema defines `work_schedule`, `ready_work` and
the wake-up triggers. The primary key is the work kind plus the local subject.
The maintenance subject is a card table ID. Placement resolution always
specifies the cards engine. Settlement uses a match ID in the card settlement
store. Transfer uses the player's operation ID. No private checkpoint or
provider payload enters a queue message.

Each CLI process repeats three bounded claims in turn. One claim takes up
to eight due rows for one kind, ordered by time and subject. PostgreSQL
skips rows locked by another selector. Selection and a random lease token
are committed in one short transaction. No transaction stays open while
a worker sleeps, another job is running or a provider is contacted.
An idle pass sleeps one second. A busy pass starts another round immediately.
A large maintenance backlog still gives the other two kinds a turn.

* Table changes refresh the deadline and invalidate obsolete leases.
  Room, profile and delegated access changes wake affected tables. A safety
  check is spread over 1800 to 3599 seconds even without a nearer deadline.
  At execution the worker reloads the placement and applies the domain rules
  under the normal room, item, table, session, account and profile locks.
  An unchanged job acknowledges its token using the time sampled before
  checking eligibility. An invitation expiring during this check stays due.
* Settlement creation and completion update the schedule in their business
  transactions. A second delivery observes the same durable result.
* Transfer due dates follow the greater of outbox due time and delivery
  lease expiry. The outbox owns the 120-second delivery lease. Its first retry
  after an uncertain result consults provider status. An unknown outcome
  leaves the hold in place. Only a confirmed failure releases it.
* An abandoned scheduler lease becomes available after 30 seconds. This
  does not override the provider lease. A failed job logs its category and
  exception type and backs off for 2, 4, 8 and then successively doubled
  seconds up to 300. No retry limit deletes outstanding work. Domain
  idempotency is essential when a slow job outlives its lease.

Use one application, PDO connection and transaction scope per job.
Keep PHP and PostgreSQL clocks synchronized. A safety check assumes an
intact schedule. Restore business data and the schedule together. The
test database uses tmpfs and is intentionally destroyed on teardown.
Restarting the workers or HTTP servers preserves the running database.

## Running and scaling

The test runner prepares a fresh workspace and initializes an empty,
guarded database. `bash scripts/check.sh` tests HTTP and one unattended
worker across restarts. To change the worker count inside an initialized
Compose run, use the same project name and private environment as the
runner, after its fixture resets are finished.

```sh
docker compose up -d --no-deps --scale worker=4 worker
docker compose logs --tail=50 worker
```

Use the standard image when scaling. The coverage probe intentionally
collects a single background service across restarts. Process monitoring
and the restart policy are independent of the durable retry mechanism.
Check the age of due rows, accumulated failures, connection pressure and
provider health before increasing concurrency.

```sql
SELECT kind, count(*) AS ready, work_time() - min(ready_at) AS oldest_seconds,
       max(failures) AS most_failures
FROM work_schedule WHERE ready_at <= work_time() GROUP BY kind;
```

## Reproduction

Run `bash scripts/check.sh load`. The optional Compose override enables
PostgreSQL's bundled pg_stat_statements and track_commit_timestamp only for this isolated benchmark.
The script stops the server after preparation and runs independent PHP CLI
processes. Results go to `reports/run-*/worker-load.jsonl`. For comparison,
use an isolated checkout of gameOctane 8af6537, gameLobby dedd9b9,
gamePlayer bc5b97a, CardGames a0116ce and CardDeck 81a9298. Copy only
the burst harness and stats override to that host copy and
replace `worker-load.php current` with `worker-load.php baseline` in
the runner. Stop after the burst script on the historical host. Baseline mode measures 20 and 200 full passes and one
100000-table pass. Allow several minutes for the original scanning worker.

Each size uses cloned practice tables with one distinct participant per
table. The synthetic catalogue bypasses room quotas during bulk insertion.
120 waiting disconnects are overdue at the end of the ordered ID range.
The remaining seats are connected. The setup projects the queue directly
for scale. PHPUnit and the restart probe exercise normal transactional
scheduling. The load harness runs the actual worker, decoding tables and
applying the real expiration command. A database trigger timestamps seat
deletion in the transaction, visible to the observer only after commit.
Repeated deletion events are deduplicated for observation; exact final composition
and unaffected-state checks decide correctness. No real transfers occur.

The legacy timer starts just before spawning PHP processes. Legacy per-job
samples measure elapsed time to deletion, including process startup. See the
remediation protocol below for the separate committed-visibility measurement. Percentiles
use nearest ranks 60, 114 and 119 of 120. Throughput divides 120 by the
last completion time. Maximum deadline lateness includes the deliberate
60-second backlog and fixture construction. Queries are top-level database
calls including transaction control and measurement probes. Session counts
include connection health checks. Peak PHP memory is per child as reported
by memory_get_peak_usage, excluding the parent and database. The historical experiment
used one burst per combination under concurrent local load. It measures
recovery of a sparse overdue set. It cannot establish sustained capacity,
a latency guarantee or full-table simultaneous settlement performance.

## Remediation measurement protocol

The revised load runner verifies the exact expected 120 table IDs and checks
the complete set of authoritative table IDs both before and after the run.
A deletion event cannot substitute for a missing target. Each target must
retain its original capacity, with zero occupants and an empty seat list.
The observer compares the checkpoint ID and maximum allowed roster size
with the listing ID, integer counts and actual seat rows. Quoted numbers
fail this check.
The runner also checks remaining seat rows and a streaming digest of every
unaffected table and participant, including table metadata, seat numbers
and reservation IDs. An equal-count, wrong-ID negative control
is rejected. DELETE triggers are diagnostic events only: normal table saves
also delete/reinsert seats. Their timestamps are **not commit timestamps**.
A separate PHP process samples committed results on its own connection.
The parent waits for the observer to be ready before starting workers. Its
final verification also checks the legacy seat deletion evidence. For the
historical one-pass control, zero progress requires an unchanged digest of
both the targets and controls. Current bursts must always finish all 120 jobs.

Run three rounds over 1,000, 10,000 and 100,000 tables. Worker order varies
by round. The second output, `worker-stream.jsonl`, compares the normal
one-second idle sleep to LISTEN/NOTIFY with a one-second polling fallback
in the load harness only. Each worker must first report an empty poll.
Each mode has three repetitions at 50, 250 and 750 ms after idle, plus
40 mixed cycles at 750 ms intervals with four and eight workers per round.
A separate silent control suppresses notifications while the listener is
active. The notification count records actual wake-ups. Each listener
uses a persistent session in the experiment. A single notification can
wake every listener, increasing empty claims and PostgreSQL sessions.
The service keeps its normal idle sleep and durable polling. This experiment
does not implement a production listener or reconnect strategy.

Each mixed cycle uses the normal join, ready, start, call and fold commands,
a settlement, a test top-up and overdue maintenance. The harness compares
the exact (kind, subject) sets at enqueue, claim, successful handler return
and committed observation. Duplicates fail the successful fixture. It
checks provider IDs, individual postings, restored transfer consistency,
ledger balances for each player, zero holds, the completed settlements,
empty rosters, table capacities and an empty schedule. Fault and restart
tests separately exercise retries and uncertain provider outcomes.

### Reading a trace

The burst stores the sampler result under `observation`. The stream stores
it at the top level. Each poll has monotonic start and end nanoseconds,
client SQL time in microseconds (execute plus fetch), and a database
statement timestamp. Subtract consecutive starts for the real interval.
The 5,000 microsecond sleep follows each poll. It is a requested pause.
Peak connections sampled from pg_stat_activity are a lower bound. The
cumulative sessions and top-level SQL totals include instrumentation,
health checks and verification. Memory peaks are per PHP process.

Each successful sample retains epoch seconds for all phases. The disposable
containers share a clock. The runner rejects missing or reversed timestamps.
Commit timestamps come from the inserting transaction of each event row
using `pg_xact_commit_timestamp(xmin)`. The transaction deleting the schedule
row also commits the domain effect for these fixtures.

| Field | Boundary |
| --- | --- |
| command_at, created_at, enqueued_at | Producer transaction start, due-schedule trigger, enqueue commit |
| claimed_at, assigned_at | Lease update trigger and claim commit |
| started_at, returned_at | Worker entry to and successful return from the handler |
| effect_at, committed_at | Schedule deletion trigger and result commit |
| observed_at | First positive SQL observation of committed terminal state |

For the stream, the latency origin is enqueue commit. For the burst, it is
the timestamp immediately before starting workers, excluding preparation.
`queue_ms` always starts at enqueue commit and therefore includes fixture
analysis and control checks in the burst. Use `assignment_ms` for comparisons
from the common origin. Add dispatch, handler entry to commit and observer
delay to get `commit_observed_ms`. The full `handler_ms` can overlap the
observer delay because releasing a transfer lease follows the business
commit. The legacy burst `ms` array records pre-commit trigger time only.
For percentile comparisons report the sample count and convention. Stream
duration includes collecting the observer report and excludes worker shutdown.
These local tests measure a sparse burst and a fixed offered load, with no
production service-level guarantee.

Immediately before a handler, after its per-job application is constructed,
WorkSchedule::start atomically checks the matching token and strict
ready_at > work_time(), then renews the 30-second scheduler lease. Expired or
replaced tokens do not count as handler starts. checked/failed also reject
expired or replaced tokens. Ordered claims retain deadline/subject priority.
Each token operation locks its matching schedule row first and evaluates expiry
in a fresh statement after any lock wait. PostgreSQL's statement clock from
before a wait cannot authorize an already expired lease. Job construction and
start-check failures schedule retries but do not count as handler starts;
failures after handler entry do count.
An already running handler can still outlive its lease: domain idempotency
remains required. The independent 120-second outbox lease is unchanged.

## Historical measurements before remediation

All timings in this table are milliseconds. The final column includes
artificial pre-ageing. The throughput column reports completions per second.

| Version | Tables | Workers | SQL | Sessions | Jobs/s | p50 | p95 | p99 | Last | Max lateness |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Scan | 1000 | 1 | 16825 | 1054 | 3.4 | 33229.534 | 35285.036 | 35361.948 | 35377.626 | 96161.477 |
| Scan | 10000 | 1 | 161727 | 10524 | 0.4 | 336279.809 | 338091.887 | 338172.319 | 338187.058 | 399296.762 |
| Scan | 100000 | 1 | 809 | 52 | n/a | n/a | n/a | n/a | n/a | n/a |
| Indexed | 1000 | 1 | 3757 | 139 | 43.5 | 1514.648 | 2643.449 | 2739.781 | 2758.993 | 63576.659 |
| Indexed | 1000 | 2 | 3774 | 139 | 77.7 | 762.448 | 1419.005 | 1523.679 | 1543.751 | 62444.088 |
| Indexed | 1000 | 4 | 3808 | 140 | 108.0 | 613.255 | 1038.038 | 1091.992 | 1110.753 | 61855.53 |
| Indexed | 1000 | 8 | 3876 | 144 | 164.6 | 412.686 | 675.653 | 713.826 | 728.824 | 61924.336 |
| Indexed | 10000 | 1 | 3757 | 139 | 40.3 | 1541.798 | 2865.977 | 2959.258 | 2980.723 | 65297.985 |
| Indexed | 10000 | 2 | 3774 | 139 | 76.7 | 823.316 | 1438.55 | 1546.943 | 1564.77 | 63081.288 |
| Indexed | 10000 | 4 | 3808 | 140 | 132.9 | 490.318 | 850.18 | 898.906 | 903.185 | 62162.79 |
| Indexed | 10000 | 8 | 3876 | 144 | 182.1 | 381.148 | 609.887 | 645.839 | 658.994 | 62527.361 |
| Indexed | 100000 | 1 | 3757 | 139 | 42.6 | 1461.903 | 2692.807 | 2795.644 | 2815.932 | 73068.741 |
| Indexed | 100000 | 2 | 3774 | 138 | 78.8 | 780.306 | 1404.575 | 1502.645 | 1522.275 | 72086.06 |
| Indexed | 100000 | 4 | 3808 | 140 | 145.2 | 443.368 | 785.222 | 812.963 | 826.289 | 70183.831 |
| Indexed | 100000 | 8 | 3893 | 144 | 230.3 | 316.434 | 501.282 | 520.738 | 521.162 | 68864.9 |

The old 100000-seat scan stopped after one pass with zero completions.
The indexed run used the ready_work index. An empty selection after
draining the largest fixture took four shared buffer hits in the measured
plan. The warm database was shared with other local verification workloads
on the same machine. Session counts include monitoring overhead.
No job in a successful burst required a retry. See BackgroundWorkerTest
for a killed selector and an unrelated failing job, WorkScheduleTest for
bounded retries, and BackgroundProbe for the real service restart.

Peak PHP memory per worker was 3,576,752 bytes in all runs. This is the
per-process peak and excludes other processes and the database.
The 10000-table run reduced calls from 161727 to 3757 with one worker,
including counters. With eight workers the 100000-table fixture delivered
230.3 completions per second over this burst. Independent runs can differ.
