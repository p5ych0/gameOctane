"""Check worker, replay and settlement observations against the exercised fixture."""
import hashlib
import json
import re

from fixture_values import READY, balances_by_player, final_tables
from journal import Journal, POLL, PSQL, number, same
from snapshot_rules import check_result

CRASHES = ('claimed', 'committing', 'committed')
# Fixed WorkSchedule contract for both exercises, in whole database seconds.
LEASE_SECONDS = 30
FIFTH_RETRY_SECONDS = 32
LOCK = ' -c "BEGIN; LOCK TABLE work_schedule IN SHARE MODE; SELECT pg_advisory_xact_lock(83004); SELECT pg_sleep(60); COMMIT"'


class Outcomes(Journal):
    def target(self, seed, paid):
        self.sql()
        match = seed.get('pending')
        self.check(isinstance(match, str) and re.fullmatch('match-[0-9a-f]{32}', match)
                   and seed.get('pending_complete') is paid, 'seed.pending match or pending_complete invalid')
        self.take('payout_target', match_id=match, already_paid=paid)
        self.sql()

    def workers(self, n):
        self.command('up', '-d', '--no-deps', '--force-recreate', '--scale', f'worker={n}', 'worker')
        self.command('ps', '-q', 'worker')
        ids = self.take('workers').get('ids')
        self.check(isinstance(ids, list) and len(ids) == n
                   and all(isinstance(k, str) and re.fullmatch('[a-f0-9]{12}', k) for k in ids)
                   and len(set(ids)) == n and self.containers.isdisjoint(ids), 'workers.ids invalid or reused')
        self.containers.update(ids)
        self.boots += n

    def boot(self):
        args = ['exec', '-T', 'tests', 'sh', '-ec', POLL]
        self.command(*args)
        self.poll(args)
        self.take('boot', distinct=self.boots)

    def start(self, n):
        if n == 2:
            self.command('exec', '-d', '-T', 'postgres', 'sh', '-ec', PSQL + LOCK)
            self.observations()
        self.workers(n)
        if n == 2:
            self.observations()
            self.take('concurrent_claims', backends=2)
            self.sql()
        self.boot()

    def stop(self):
        self.command('stop', '-t', '2', 'worker', 'app')
        self.command('ps', '-q', 'worker', 'app', 'peer')
        self.sql()

    def crash(self):
        if self.case != "committed":
            self.sql()
        self.workers(1)
        self.observations(3)
        self.command('kill', '-s', 'SIGKILL', 'worker')
        committed = self.case == 'committed'
        self.observations(3 if committed else 5)
        row = self.take('killed', barrier=self.case, exit=137, controlled_expiry=not committed)
        pattern = r't\|0\|1' if committed else r'f\|1\|0'
        self.check(re.fullmatch(pattern + r'\|[1-9][0-9]*\|[a-f0-9]{32}', row['observed']),
                   'killed.observed contradicts commit boundary')
        entries = int(row['observed'].split('|')[3])
        self.check(self.seed['journal_count'] + int(committed) <= entries <= 19, 'killed journal count invalid')

    def payout(self, seed, hosted=False):
        self.observations(2)
        claims = 0 if seed['pending_complete'] else 2 if self.case in CRASHES[:2] else 1
        # One posting per settlement applies only to this single-asset exercise.
        expected = dict(match_id=seed['pending'], postings=1, jobs=1, receipts=1)
        self.take('payout', source='player_records.journal', claims=claims, **expected)
        self.sql()
        if hosted:
            raw = self.fixture('hosted-payout')
            self.check(same(raw, dict(expected, balances=[[2990, 0], [3010, 0]])),
                       'hosted-payout.value conflicts with the journal or guest balances')
            self.take('payout_check', **raw)
        else:
            self.tests('php', 'scripts/dr/fixture.php', 'verify')
            self.take('payout_check', **expected)

    def business(self):
        value = self.take('verify')['value']
        for key, expected in dict(balances=[[8870, 1200, 0], [7550, 2400, 0]], journal=19, settlements=3,
                                  provider_effects={'dr-topup': 1, 'dr-withdrawal': 1},
                                  reserves=dict(active=2, expired=1, held=1, settled=6),
                                  command_replayed=True, unchanged_on_replay=True, withdrawal_replayed=True).items():
            self.check(same(value.get(key), expected), f'verify.{key} invalid')
        self.check(same(value.get('owners'), balances_by_player()), 'verify.owners incorrect')
        self.check(same(value.get('tables'), final_tables()), 'verify.tables incorrect')
        self.check(value.get('maintenance') == ['table-dr-paused', 'table-dr-waiting'], 'verify.maintenance incorrect')
        if self.case == 'control':
            self.control = value
        self.check(same(value, self.control), 'verify differs from control')
        return value

    def dispatch(self, remote):
        retry = self.case.startswith(('external-', 'unavailable-'))
        n = 2 if retry else 1
        self.observations(5 if remote else 2)
        self.take('dispatch', counts=f'dr-topup|{n}|true\ndr-withdrawal|{n}|true',
                  reconciled='2' if retry else '0', resends=(0 if retry else 2) if remote else None)

    def play(self, ready, n, seed):
        if self.case in CRASHES:
            self.crash()
        lease = self.case == 'lease-1'
        target_time = self.consumed
        self.sql(2 if lease else 1)
        self.start(n)
        played = self.fixture('play')
        self.interval('action_ms')
        self.check(same(ready, READY), 'ready turn, legal action or state invalid')
        expected = dict(READY, settling=True, session_revision=seed['active']['session_revision'] + 1)
        self.check(same(played, expected), 'play action or session revision invalid')
        if lease:
            polls = self.observations(2)
            wait = self.take('lease_wait', samples=polls - 1)
            self.lease_limit = (self.consumed - target_time) / 1000 + 1
            self.check(all(type(wait[k]) is int and wait[k] > 0 for k in ('observed_at', 'ready_at'))
                       and wait['observed_at'] >= wait['ready_at'], 'lease_wait before deadline')
        self.check(self.fixture('drain').get('drained') is True, 'drain incomplete')
        self.drain_limit = (self.consumed - target_time) / 1000 + 1

    def times(self, row, hosted=False):
        keys = ['audits_ms', 'drained_ms', 'verified_ms']
        if not hosted:
            keys[1:1] = ['http_ms', 'action_ms']
        times = [row.get(k) for k in keys]
        self.check(all(map(number, times)) and all(a < b for a, b in zip(times, times[1:]))
                   and times[-1] <= self.time, 'result timing out of order')

        # All measured intervals must admit one common start. The only slack is
        # for three-decimal rounding of the monotonic millisecond timestamps.
        start, end = self.intervals['start']
        for key in keys:
            lower, upper = self.intervals[key]
            start = max(start, lower - row[key] - .003)
            end = min(end, upper - row[key] + .003)
            self.check(start <= end, f'result.{key} timing inconsistent with observed events')

    def resume(self, n, state, remote=None):
        paid = self.case.startswith('paid-')
        seed = self.paid if paid else self.seed
        self.gate(initial=state)
        self.check(same(seed, self.fixture('checkpoint')), 'checkpoint differs from seed or paid match')
        if remote:
            self.sql(3)
            self.take('attach', independent_sha256=remote)
            self.gate()
        self.interval('audits_ms')
        self.command('up', '-d', '--no-deps', '--wait', 'app')
        self.command('ps', '-q', 'app')
        ready = self.fixture('ready')
        self.interval('http_ms')
        self.target(seed, paid)
        self.play(ready, n, seed)
        self.interval('drained_ms')
        self.command('ps', '-q', 'worker')
        self.command('restart', '-t', '2', 'worker')
        self.command('ps', '-q', 'worker')
        self.boots += n
        self.boot()
        self.payout(seed)
        value = self.business()
        digest = hashlib.sha256(json.dumps(value, sort_keys=True).encode()).hexdigest()
        self.stop()
        self.dispatch(remote)
        counts = self.gate()
        check_result(self.check, counts, value)
        self.check(counts['work_schedule'] == 2 and counts['table_seats'] == counts['settlement_jobs'] == 3,
                   'final snapshot work_schedule, table_seats or settlement_jobs inconsistent')
        row = self.result(outcome='pass', workers=n, business_sha256=digest)
        self.times(row)
        self.schedule(row['due'], paid)

    def schedule(self, due, paid):
        if paid or self.case == 'committed':
            self.check(due == '', 'result.due already settled')
            return
        lease = self.case.startswith(('lease-', 'expired-')) or self.case in CRASHES
        failures = 5 if self.case.startswith('retry-') else 0
        self.check(re.fullmatch(r'-?[0-9]+\|' + str(failures) + r'\|' + ('t' if lease else 'f'), due),
                   'result.due lease or retries invalid')
        seconds = int(due.split('|')[0])
        self.check(self.case != 'lease-1' or 0 < seconds <= self.lease_limit, 'result.due lease was not live')
        maximum = LEASE_SECONDS if self.case.startswith('lease-') else FIFTH_RETRY_SECONDS if failures else 0
        self.check(seconds <= maximum, 'result.due exceeds scheduling limit')
        if self.case.startswith('expired-') or self.case in CRASHES:
            self.check(seconds <= -1, 'result.due invalid controlled expiry')
        # Account for the deliberate one-second expiry and SQL clock rounding.
        self.check(-self.time / 1000 - 2 <= seconds <= self.drain_limit, 'result.due outside observed exercise')
