"""Independent acceptance profile for the two supported recovery exercises."""
import json
import re

from fixture_values import opening
from journal import CLIENT, number, same, sha
from outcomes import CRASHES, Outcomes
from snapshot_rules import check_marker

CORRUPT = {'S1': 'settlements', 'S2': 'sessions', 'S3': 'maintenance', 'S4': 'sessions',
           'S5': 'cards', 'C3': 'cards'}
LINKS = ('D1-table', 'D1-match', 'D1-split')
HOSTED = ('C1', 'C2-table', 'C2-item', 'C2-placement')


# Only the intended logical rows may change between the clean import and
# the damaged dump. An update changes the digest even when its count is stable.
DAMAGE = {
    'S1': dict(work_schedule=-1), 'S2': dict(game_sessions=0), 'S3': dict(work_schedule=-1),
    'S4': dict(game_tables=0), 'S5': dict(player_history=-1, player_records=-1),
    'C3': dict(player_history=0, player_records=0), 'C1': dict(player_records=-1),
    'C2-table': dict(game_tables=-1), 'C2-item': dict(catalog_records=-1),
    'C2-placement': dict(catalog_records=-1), 'D1-table': dict(game_sessions=0),
    'D1-match': dict(game_sessions=0), 'D1-split': dict(game_sessions=1),
}


class ExerciseLog(Outcomes):
    def prepare(self):
        self.command('ps', '-aq')
        self.fresh(first=True)
        for name in ('permissions', 'prepare'):
            self.command('run', '--rm', '--no-deps', '-T', name)
        self.command('up', '-d', '--no-deps', 'tests')
        self.command('ps', '-q', 'tests')
        args = self.peek().get('args')
        self.check(isinstance(args, list) and len(args) > 3 and re.fullmatch('[0-9]+:[0-9]+', args[3]),
                   'command missing test user')
        self.user = args[3]
        self.tests('ln', '-s', '../../gameOctane/vendor', '../gameLobby/integration/vendor')
        self.isolated()
        self.sql(2)
        self.take('postgres', archive_mode='off')
        self.tests('python3', '-B', 'scripts/dr/test_payout.py')
        self.take('payout_tests', passed=True)

    def result(self, **fields):
        if fields['outcome'] != 'rejected':
            self.interval('verified_ms')
        row = self.take('result', **fields)
        self.results.append({k: v for k, v in row.items() if k not in ('event', 'elapsed_ms')})
        return row

    def rejection(self, reason, name='base'):
        original = self.restore(name, was_empty=self.case == 'S1')
        if self.case == 'C3':
            value = self.fixture('hosted-corrupt')
            self.check(value.get('match_id') == self.seed['paid'], 'hosted-corrupt.match_id differs from seed')
        else:
            self.sql()
        damaged = self.backup(self.case)
        changes = {k: damaged[0][k] - n for k, n in original[0].items()
                   if damaged[1][k] != original[1][k] or damaged[0][k] != n}
        self.check(changes == DAMAGE[self.case] and same(original[2], damaged[2]),
                   'backup snapshot unexpected corruption or sequence change')
        if self.case == 'D1-match':
            # Both edits start from base. Changing a match cannot produce
            # the same retained sessions as moving that session to another table.
            moved = self.copies['D1-table'][1]
            self.check(damaged[1]['game_sessions'] != moved[1]['game_sessions'],
                       'game_sessions digest identical after D1-table and D1-match')
        state = self.restore(self.case)
        self.gate(reason, state)
        self.offline()
        self.result(outcome='rejected', reason=reason, write_service=False)

    def damaged(self, current):
        self.case = 'checksum'
        self.fresh()
        if current:
            row = self.take('checksum_mismatch', expected_sha256=self.copies['base'][0]['sha256'])
            actual = row.get('actual_sha256')
            self.check(sha(actual) and actual != row['expected_sha256'], 'checksum_mismatch.actual_sha256')
        self.offline()
        self.result(outcome='rejected', reason='checksum', write_service=False)
        self.case = 'import'
        self.fresh(was_empty=True)
        self.pg('exec pg_restore -e --single-transaction -O -x' + CLIENT, code=1)
        self.sql()
        if current:
            self.take('import_rollback', empty=True, sha256=actual)
        self.offline()
        self.result(outcome='rejected', reason='import', write_service=False)

    def provider(self, outage):
        self.case = 'outage' if outage else 'before-first-send'
        self.restore('base')
        self.tests('php', 'scripts/dr/inject.php', 'unavailable' if outage else 'timeout')
        if outage:
            self.sql(2)
            self.backup('pending')
            self.tests('php', 'scripts/dr/inject.php', 'lost')
        self.sql(3)
        lost = self.take('lost', attempts='dr-topup|1|false\ndr-withdrawal|1|false')
        remote = lost.get('independent_sha256')
        self.check(sha(remote), 'lost.independent_sha256 missing')
        self.pair('external' if outage else 'idempotent-send', 'pending' if outage else 'base', remote)
        if outage:
            self.pair('unavailable', 'pending')

    def boundary(self):
        self.case = 'boundary'
        self.restore('base')
        boundary_state = self.backup('boundary')
        self.tests('php', 'scripts/dr/inject.php', 'marker')
        self.sql(2)
        state = self.restore('boundary')
        self.sql()
        row = self.take('rpo', missing=1)
        self.check(re.fullmatch(r'initial-[a-f0-9]{64}\|succeeded', row['marker'])
                   and re.fullmatch(r'transfer-top-up-succeeded-[a-f0-9]{64}\|[1-9][0-9]*\|[1-9][0-9]*', row['posting'])
                   and number(row['confirmed_ms']) and number(row['loss_window_ms'])
                   and row['confirmed_ms'] <= row['loss_window_ms'], 'invalid rpo marker or observation window')
        check_marker(self.check, boundary_state[2], row['posting'])
        start, end = self.intervals['start']
        boundary = self.copies['boundary'][0]['boundary_ms']
        self.check(start - .003 <= boundary + row['confirmed_ms'] <= boundary + row['loss_window_ms'] <= end + .003,
                   'rpo timing inconsistent with restore')
        self.resume(1, state)
        self.case = 'boundary-repeat'
        self.resume(2, self.restore('boundary'))

    def pair(self, name, source, remote=None):
        for n in (1, 2):
            self.case = f'{name}-{n}'
            self.resume(n, self.restore(source), remote)

    def controls(self):
        self.case = 'control'
        self.seed = self.fixture('seed')
        opening(self.check, self.seed, False)
        self.backup('base')
        self.interval('start')
        self.resume(1, self.copies['base'][1])
        self.pair('mixed', 'base')
        for mode in ('lease', 'expired', 'retry'):
            self.case = 'source-' + mode
            self.restore('base')
            retry = mode == 'retry'
            if retry:
                self.sql()
            self.tests('php', 'scripts/dr/inject.php', 'retry' if retry else 'lease')
            if mode == 'expired':
                self.sql()
            self.backup(mode)
            self.pair(mode, mode)
        for case in CRASHES:
            self.case = case
            self.resume(2, self.restore('base'))

    def validate(self, current):
        self.prepare()
        self.controls()
        self.provider(True)
        self.provider(False)
        self.boundary()
        self.damaged(current)
        for case, phase in CORRUPT.items():
            self.case = case
            self.rejection(phase)
        if current:
            for case in LINKS:
                self.case = case
                self.rejection('cards')
        self.case = 'clean-after-rejections'
        self.resume(2, self.restore('base'))
        self.case = 'paid-source'
        self.fresh()
        self.tests('php', 'scripts/initialize.php')
        self.paid = self.fixture('paid')
        opening(self.check, self.paid, True)
        self.check(self.seed['pending'] != self.paid['pending'], 'paid seed reuses pending match')
        self.backup('paid')
        self.pair('paid', 'paid')
        self.hosted()
        self.command('down', '--volumes', '-t', '2')
        self.take('complete')
        self.check(next(self.stream, None) is None, 'event after complete')
        return self.results

    def hosted(self):
        self.case = 'hosted-source'
        self.fresh()
        self.tests('php', 'scripts/initialize.php')
        seed = self.fixture('hosted-seed')
        self.gate()
        self.backup('hosted')
        for case in HOSTED:
            self.case = case
            self.rejection('catalog', 'hosted')
        self.case = 'C1-C2'
        self.gate(initial=self.restore('hosted'))
        self.interval('audits_ms')
        self.check(same(seed, self.fixture('owner')), 'owner differs from hosted-seed')
        self.check(seed['pending'] not in (self.paid['pending'], self.seed['pending']), 'hosted-seed match reused')
        self.target(seed, False)
        self.start(2)
        self.observations()
        self.interval('drained_ms')
        self.stop()
        self.payout(seed, hosted=True)
        counts = self.gate()
        self.check(counts['table_seats'] == counts['work_schedule'] == 0, 'hosted-payout table_seats or work_schedule')
        seat = self.fixture('hosted-seat')
        self.check(same(seat, dict(listed=True, occupied=1)), 'hosted-seat invalid')
        counts = self.gate()
        self.check(counts['table_seats'] == counts['work_schedule'] == 1, 'hosted-seat table_seats or work_schedule')
        self.times(self.result(outcome='hosted', workers=2), hosted=True)


def full(path, profile='c1-c4', matrix=None):
    if profile not in ('c1-c4', 'd1'):
        raise ValueError('Unknown recovery profile')
    with path.open('rb') as stream:
        log = ExerciseLog(stream)
        try:
            results = log.validate(profile == 'd1')
        except (KeyError, TypeError, AttributeError, IndexError, OverflowError, RecursionError):
            raise ValueError(f'{log.case} line {log.line}: {log.field} missing or malformed evidence field') from None
    if matrix is not None and not same(results, json.loads(matrix.read_bytes())):
        raise ValueError('matrix.json differs from result events')
    rejected = sum(row['outcome'] == 'rejected' for row in results)
    return dict(profile=profile, results=len(results), verified_payouts=len(results)-rejected, rejected_cases=rejected)
