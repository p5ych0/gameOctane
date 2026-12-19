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
PostgreSQL's bundled pg_stat_statements only on this isolated benchmark.
The script stops the server after preparation and runs independent PHP CLI
processes. Results go to `reports/run-*/worker-load.jsonl`. For comparison,
use an isolated checkout of gameOctane 8af6537, gameLobby dedd9b9,
gamePlayer bc5b97a, CardGames a0116ce and CardDeck 81a9298. Copy only
the new load harness, stats override and runner to that host copy and
replace `worker-load.php current` with `worker-load.php baseline` in
the copied runner. Baseline mode measures 20 and 200 full passes and one
100000-table pass. Allow several minutes for the original scanning worker.

Each size uses cloned practice tables with one distinct participant per
table. The synthetic catalogue bypasses room quotas during bulk insertion.
120 waiting disconnects are overdue at the end of the ordered ID range.
The remaining seats are connected. The setup projects the queue directly
for scale. PHPUnit and the restart probe exercise normal transactional
scheduling. The load harness runs the actual worker, decoding tables and
applying the real expiration command. A database trigger timestamps seat
deletion in the transaction, visible to the observer only after commit.
A unique result key rejects duplicate deletions. No real transfers occur.

The timer starts just before spawning PHP processes. Per-job samples
measure elapsed time to deletion, including process startup. Percentiles
use nearest ranks 60, 114 and 119 of 120. Throughput divides 120 by the
last completion time. Maximum deadline lateness includes the deliberate
60-second backlog and fixture construction. Queries are top-level database
calls including transaction control and measurement probes. Session counts
include connection health checks. Peak PHP memory is per child as reported
by memory_get_peak_usage, excluding the parent and database. The experiment
is one burst per combination under concurrent local load. It measures
recovery of a sparse overdue set. It cannot establish sustained capacity,
a latency guarantee or full-table simultaneous settlement performance.

## Measurements on 19 December 2026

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
