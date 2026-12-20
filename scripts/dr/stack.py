"""Disposable Octane project. No external database parameters or imported files."""
import base64
import hashlib
import json
import os
from pathlib import Path
import secrets
import subprocess
import time

ROOT = Path(__file__).resolve().parents[2]
CLIENT = ' -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
SQL = 'psql -XqAt -v ON_ERROR_STOP=1' + CLIENT


def require(value, reason):
    if not value:
        raise RuntimeError(reason)


def ms(start):
    return round((time.monotonic() - start) * 1000, 3)


def digest(data):
    return hashlib.sha256(data).hexdigest()


class Stack:
    def __init__(self, report):
        self.report = report
        self.run = f'{int(time.time())}-{os.getpid()}-{secrets.randbits(48)}'
        self.name = 'octane-dr-' + self.run
        self.env = {key: os.environ[key] for key in ('PATH', 'HOME', 'XDG_RUNTIME_DIR') if key in os.environ}
        self.user = f'{os.getuid()}:{os.getgid()}'
        self.env.update(CUID=str(os.getuid()), CGID=str(os.getgid()), INTEGRATION_RUN=self.run,
                        APP_KEY='base64:' + base64.b64encode(secrets.token_bytes(32)).decode())
        for name in ('ADA', 'BOHDAN', 'SPECTATOR', 'REPLACEMENT'):
            self.env[name + '_TOKEN'] = secrets.token_hex(32)
        self.prefix = ['docker', 'compose', '--env-file', '/dev/null', '-p', self.name,
                       '-f', 'docker-compose.yml', '-f', 'scripts/dr/compose.yml']
        self.started = time.monotonic()
        self.case = 'prepare'
        self.systems = set()
        self.approved = False

    def record(self, event, **fields):
        row = dict(case=self.case, event=event, elapsed_ms=ms(self.started), **fields)
        with (self.report / 'events.jsonl').open('a') as file:
            print(json.dumps(row, sort_keys=True), file=file)

    def call(self, *args, data=b'', expected=0, timeout=180):
        start = time.monotonic()
        result = subprocess.run(self.prefix + list(args), input=data, capture_output=True,
                                env=self.env, cwd=ROOT, timeout=timeout)
        self.record('command', args=args, code=result.returncode, ms=ms(start))
        if result.returncode != expected:
            if 'scripts/dr/fixture.php' in args and result.stderr.startswith(b'Fixture failed in '):
                print(result.stderr.decode()[:200])
            raise RuntimeError(f'{args} exited {result.returncode}, expected {expected}')
        return result.stdout if expected == 0 else result.stderr

    def pg(self, command, data=b'', expected=0):
        return self.call('exec', '-T', 'postgres', 'sh', '-ec', 'exec ' + command, data=data, expected=expected)

    def sql(self, sql):
        return self.pg(SQL, sql.encode()).decode().strip()

    def php(self, *args, **options):
        return self.call('exec', '-T', '-u', self.user, 'tests', 'php', *args, **options)

    def fixture(self, action):
        value = json.loads(self.php('scripts/dr/fixture.php', action))
        if action == 'verify':
            # Per-run match IDs must stay out of the cross-snapshot business digest.
            self.record('payout_check', **value.pop('payout_check'))
        self.record(action, value=value)
        return value

    def ids(self, *services):
        return self.call('ps', '-q', *services).decode().split()

    def inspect(self, container, field):
        return subprocess.check_output(['docker', 'inspect', '--format', field, container],
                                       env=self.env, timeout=10).decode().strip()

    def owned(self, service, count=1):
        ids = self.ids(service)
        require(len(ids) == count, 'Unexpected service count for ' + service)
        for container in ids:
            label = self.inspect(container, '{{index .Config.Labels "com.docker.compose.project"}}')
            require(label == self.name, 'Unexpected Compose owner')
        return ids

    def fresh(self):
        self.call('up', '-d', '--no-deps', '--wait', 'postgres')
        container, = self.owned('postgres')
        identity = self.sql('SELECT system_identifier FROM pg_control_system()')
        require(identity.isdecimal() and identity not in self.systems, 'PostgreSQL reused')
        self.systems.add(identity)
        require(self.empty(), 'Expected an empty replacement database')
        self.record('empty', system=identity, container=container[:12])

    def empty(self):
        return self.sql("SELECT current_database(), count(*) FROM pg_tables WHERE schemaname='public'") == 'gamelobby_test|0'

    def isolated(self):
        self.owned('postgres')
        row = self.sql('SELECT run_id, database_name, current_database() FROM integration_guard')
        require(row == self.run + '|gamelobby_test|gamelobby_test', 'Wrong isolation guard')

    def offline(self):
        require(not self.ids('worker', 'app', 'peer'), 'Service running during restore')
        end = time.monotonic() + 5
        while True:
            count = self.sql('SELECT count(*) FROM pg_stat_activity WHERE datname=current_database() AND pid<>pg_backend_pid()')
            if count == '0':
                return
            require(time.monotonic() < end, 'Unexpected database sessions')
            time.sleep(.1)

    def prepare(self):
        self.fresh()
        for service in ('permissions', 'prepare'):
            self.call('run', '--rm', '--no-deps', '-T', service, timeout=600)
        self.call('up', '-d', '--no-deps', 'tests')
        self.owned('tests')
        self.call('exec', '-T', '-u', self.user, 'tests', 'ln', '-s', '../../gameOctane/vendor', '../gameLobby/integration/vendor')
        self.isolated()
        self.record('postgres', version=self.sql('SHOW server_version'), archive_mode=self.sql('SHOW archive_mode'))

    def replace(self):
        self.approved = False
        self.offline()
        self.owned('postgres')
        if not self.empty():
            self.isolated()
        self.call('rm', '-s', '-f', 'postgres')
        self.fresh()

    def stop(self):
        self.call('stop', '-t', '2', 'worker', 'app')
        self.offline()
        self.approved = False

    def workers(self, count, barrier=False):
        require(self.approved, 'Worker start denied')
        self.env['DR_AFTER_COMMIT'] = '1' if barrier else '0'
        self.call('up', '-d', '--no-deps', '--force-recreate', '--scale', f'worker={count}', 'worker')
        ids = self.owned('worker', count)
        self.record('workers', ids=[i[:12] for i in ids])
        return ids

    def open(self):
        require(self.approved, 'HTTP start denied')
        self.call('up', '-d', '--no-deps', '--wait', 'app')
        self.owned('app')
        self.fixture('ready')
