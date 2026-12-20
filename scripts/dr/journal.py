"""Read ordered DR observations. Errors identify a location without echoing payloads."""
import json
import math
import re

from snapshot_rules import check_snapshot, logical, next_available

CLIENT = ' -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
PSQL = 'exec psql -XqAt -v ON_ERROR_STOP=1' + CLIENT
POLL = 'if test -f reports/background-workers.txt; then cat reports/background-workers.txt; fi'
CLI = '../gameLobby/integration/scripts/verify-restored.php'
STAGES = 'sequence transfers references history reserves participations sessions settlements maintenance catalog cards ledger'.split()
TABLES = set('catalog_records command_receipts controller_grants demo_engines game_sessions game_tables host_claims '
             'integration_guard player_history player_records provider_remote room_grants settlement_jobs table_seats work_schedule'.split())
SUCCESS = ('Restored sequence, transfers, outbox, provider claims, history, reservations, participations, tables, '
           'sessions, schedules, catalogue, owners, card history and ledger verified.')


def number(value):
    return type(value) in (int, float) and 0 <= value < math.inf


def sha(value):
    return isinstance(value, str) and re.fullmatch('[0-9a-f]{64}', value)


def same(a, b):
    # Python otherwise considers True, 1 and 1.0 interchangeable.
    return json.dumps(a, sort_keys=True) == json.dumps(b, sort_keys=True)


def invalid_number(_):
    raise ValueError('Invalid number')


def unique(pairs):
    obj = dict(pairs)
    if len(obj) != len(pairs):
        raise ValueError('Duplicate JSON key')
    return obj


class Journal:
    def __init__(self, stream):
        self.stream = enumerate(stream, 1)
        self.case = 'prepare'
        self.line = 0
        self.time = 0
        self.consumed = 0
        self.field = 'journal'
        self.intervals = {}
        self.user = None
        self.containers = set()
        self.systems = set()
        self.copies = {}
        self.archives = {}
        self.results = []
        self.pending = None
        self.boots = 0

    def check(self, condition, reason):
        if not condition:
            raise ValueError(f'{self.case} line {self.line}: {reason}')

    def read(self, expected):
        if self.pending is not None:
            row, self.pending = self.pending, None
            return row
        pair = next(self.stream, None)
        self.check(pair, f'incomplete journal, expected {expected}')
        self.line, raw = pair
        try:
            row = json.loads(raw, object_pairs_hook=unique, parse_constant=invalid_number)
        except (ValueError, RecursionError):
            self.check(False, f'invalid JSON before {expected}')
        self.check(isinstance(row, dict), 'expected JSON object')
        if row.get('event') == 'result' and self.results and row.get('case') == self.results[-1]['case']:
            self.check(False, f"duplicate result for {self.results[-1]['case']}")
        self.check(row.get('case') == self.case, f'missing or unexpected scenario, expected {self.case} {expected}')
        instant = row.get('elapsed_ms')
        self.check(number(instant) and instant >= self.time, f'elapsed_ms out of order before {expected}')
        self.time = instant
        return row

    def take(self, event, **fields):
        self.field = event
        row = self.read(event)
        self.consumed = row['elapsed_ms']
        if row.get('event') == 'command' and event != 'command':
            self.check(False, f'unexpected command before {event}')
        self.check(row.get('event') == event, f'unexpected event order or duplicate, expected {event}')
        for field, expected in fields.items():
            self.check(field in row and same(row[field], expected), f'{event}.{field} differs from expected value')
        return row

    def command(self, *args, code=0):
        previous = self.consumed
        row = self.take('command', code=code)
        self.check(number(row.get('ms')) and row['ms'] <= self.time - previous + .003, 'invalid command duration')
        actual = row.get('args')
        self.check(actual == list(args), f'unexpected command or service, expected {args[0]} {args[-1].split("/")[-1]}')

        return row['ms']

    def tests(self, *args, code=0):
        return self.command('exec', '-T', '-u', self.user, 'tests', *args, code=code)

    def fixture(self, name):
        self.tests('php', 'scripts/dr/fixture.php', name)
        value = self.take(name).get('value')
        self.check(isinstance(value, dict), f'{name}.value missing')
        return value

    def pg(self, statement, code=0):
        return self.command('exec', '-T', 'postgres', 'sh', '-ec', statement, code=code)

    def sql(self, count=1):
        for _ in range(count):
            self.pg(PSQL)

    def observations(self, minimum=1):
        self.sql(minimum)
        return minimum + self.poll(['exec', '-T', 'postgres', 'sh', '-ec', PSQL])

    def offline(self):
        self.command('ps', '-q', 'worker', 'app', 'peer')
        self.observations()

    def poll(self, args):
        # Repeated successful observations are allowed without fixing a machine's polling frequency.
        n = 0
        while self.peek().get('args') == args:
            self.command(*args)
            n += 1
        return n

    def peek(self):
        if self.pending is None:
            self.pending = self.read('command or event')
        return self.pending

    def isolated(self):
        self.command('ps', '-q', 'postgres')
        self.sql()

    def fresh(self, first=False, was_empty=False):
        if not first:
            self.offline()
            self.isolated()
            if not was_empty:
                self.isolated()
            self.command('rm', '-s', '-f', 'postgres')
        self.command('up', '-d', '--no-deps', '--wait', 'postgres')
        self.isolated()
        self.sql()
        row = self.take('empty')
        for key, pool, pattern in [('system', self.systems, '[0-9]+'), ('container', self.containers, '[a-f0-9]{12}')]:
            value = row.get(key)
            self.check(isinstance(value, str) and re.fullmatch(pattern, value) and value not in pool,
                       f'empty.{key} missing or reused')
            pool.add(value)

    def snapshot(self):
        self.tests('php', 'scripts/dr/audit.php', 'snapshot')
        row = self.take('snapshot')
        counts, hashes, seq = row.get('counts'), row.get('hashes'), row.get('sequence')
        self.check(isinstance(counts, dict) and counts.keys() == TABLES
                   and all(type(x) is int and x >= 0 for x in counts.values()), 'snapshot.counts invalid')
        self.check(isinstance(hashes, dict) and hashes.keys() == TABLES and all(map(sha, hashes.values())),
                   'snapshot.hashes invalid')
        check_snapshot(self.check, counts, hashes, seq)
        return counts, hashes, seq

    def interval(self, name):
        # A stopwatch reading is taken between two recorded observations.
        row = self.peek()
        end = row['elapsed_ms']
        if row.get('event') == 'command':
            self.check(number(row.get('ms')), 'invalid command duration')
            end -= row['ms']
        self.intervals[name] = (self.consumed, end)

    def backup(self, name):
        self.offline()
        self.isolated()
        state = self.snapshot()
        before = self.consumed
        dump = self.pg('exec pg_dump -Fc' + CLIENT)
        dumped = self.consumed
        listing = self.pg('exec pg_restore -l')
        listed = self.consumed - listing
        self.pg('exec pg_restore -f /dev/null')
        self.check(same(state, self.snapshot()), 'snapshot changed during backup')
        verified = self.consumed
        row = self.take('backup', name=name)
        self.check(sha(row.get('sha256')) and type(row.get('size')) is int and row['size'] > 0, 'backup digest or size')
        self.check(all(number(row.get(k)) for k in ('boundary_ms', 'dump_ms', 'verified_ms'))
                   and row['dump_ms'] <= row['verified_ms'] and row['boundary_ms'] <= self.time, 'backup times')
        start = row['boundary_ms']
        self.check(before - .003 <= start <= dumped - dump + .003
                   and dumped - .003 <= start + row['dump_ms'] <= listed + .003
                   and verified - .003 <= start + row['verified_ms'] <= self.time + .003, 'backup times inconsistent')
        self.register_backup(name, row, state)
        return state

    def register_backup(self, name, row, state):
        digest = row['sha256']
        if digest in self.archives:
            size, previous = self.archives[digest]
            self.check(size == row['size'], 'backup.sha256 reused with different size')
            self.check(same(logical(previous), logical(state)), 'backup.sha256 reused with different logical snapshot')
        else:
            self.archives[digest] = row['size'], state
        self.copies[name] = row, state

    def restore(self, name, was_empty=False):
        self.interval('start')
        self.fresh(was_empty=was_empty)
        original, state = self.copies[name]
        empty = self.consumed
        duration = self.pg('exec pg_restore -e --single-transaction -O -x' + CLIENT)
        earliest = self.consumed - original['boundary_ms']
        row = self.take('import', sha256=original['sha256'])
        self.check(number(row.get('import_ms')) and number(row.get('age_ms'))
                   and duration - .003 <= row['import_ms'] <= self.time - empty + .003
                   and row['import_ms'] <= row['age_ms'] <= self.time, 'invalid import timing')
        self.check(earliest - .003 <= row['age_ms'] <= self.time - original['boundary_ms'] + .003,
                   'import.age_ms inconsistent with backup boundary')
        self.isolated()
        new = self.snapshot()
        self.take('exact', old_log_cnt=state[2]['log_cnt'], new_log_cnt=new[2]['log_cnt'])
        self.check(same(logical(new), logical(state)), 'import snapshot differs from backup')
        return new

    def gate(self, failure=None, initial=None):
        self.offline()
        self.isolated()
        state = self.snapshot()
        if failure != 'sequence':
            next_available(self.check, state[2])
        self.check(initial is None or same(initial, state), 'snapshot changed before gate')
        stages = STAGES[:STAGES.index(failure)+1] if failure else STAGES
        cli = f'Restore rejected during {failure}: DomainException' if failure else SUCCESS
        for _ in range(2):
            audit = self.tests('php', 'scripts/dr/audit.php', 'audit')
            self.check(same(self.snapshot(), state), 'gate audit changed snapshot')
            self.tests('php', CLI, code=int(failure is not None))
            row = self.take('gate', failure=failure, cli=cli)
            durations = row.get('durations')
            self.check(isinstance(durations, dict) and durations.keys() == set(stages)
                       and all(map(number, durations.values())), 'gate.durations unexpected stages')
            self.check(sum(durations.values()) <= audit + .01, 'gate.durations exceed audit time')
            self.check(same(self.snapshot(), state), 'gate CLI changed snapshot')
        self.offline()
        return state[0]
