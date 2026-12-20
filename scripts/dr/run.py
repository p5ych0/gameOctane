"""Long, destructive-only-inside-a-new-Compose-project disaster recovery tests."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time

sys.dont_write_bytecode = True
from exercise import full
from mutations import verify_controls
from session_faults import damage
from faults import BARRIERS, PENDING, TARGET, attach, attempts, confirm_provider, crash, provider_copy
from faults import count_claims, confirm_claims, lease_check, observe, synchronize, worker_ids
from recovery import Backup, Rejected, backup, gate, restore
from stack import ROOT, Stack, digest, ms, require

BAD = {
    'S1': ('settlements', "DELETE FROM work_schedule WHERE kind='settlement'"),
    'S2': ('sessions', "UPDATE game_sessions SET revision=revision+1 WHERE table_id='table-dr-active'"),
    'S3': ('maintenance', "DELETE FROM work_schedule WHERE kind='maintenance' AND subject='table-dr-waiting'"),
    'S4': ('sessions', "UPDATE game_tables SET owner_id='1002' WHERE id='table-dr-waiting'"),
    'S5': ('cards', """
        DELETE FROM player_history WHERE kind='game' AND player_id='1001'
            AND match_id=(SELECT match_id FROM settlement_jobs WHERE item_id='dr-paid');
        DELETE FROM player_records WHERE kind='game' AND player_id='1001'
            AND match_id=(SELECT match_id FROM settlement_jobs WHERE item_id='dr-paid')
    """)
}


class Exercise:
    def __init__(self, stack, private):
        self.s = stack
        self.private = private
        self.boots = 0
        self.control = None
        self.matrix = []

    def case(self, name):
        self.s.case = name
        print(name, flush=True)

    def result(self, **fields):
        row = dict(case=self.s.case, **fields)
        self.matrix.append(row)
        self.s.record('result', **fields)
        (self.s.report / 'matrix.json').write_text(json.dumps(self.matrix, indent=2) + '\n')

    def resume(self, start, count, point=None, retried=False, external=None):
        s = self.s
        gate(s)
        checkpoint = s.fixture('checkpoint')
        if external:
            attach(s, external)
            gate(s)
        audited = ms(start)
        s.open()
        http = ms(start)
        target = count_claims(s, checkpoint)
        if point:
            crash(s, point)
            self.boots += 1
        due = s.sql('SELECT ready_at-work_time(), failures, lease IS NOT NULL FROM work_schedule' + PENDING)
        if s.case == 'lease-1':
            require(due and int(due.split('|')[0]) > 0, 'Live lease expired before worker start')
            initial = s.sql("SELECT ready_at||'|'||md5(lease) FROM work_schedule" + PENDING)
        original = synchronize(s, count)
        self.boots += count
        worker_ids(s, self.boots)
        s.fixture('play')
        action = ms(start)
        if s.case == "lease-1":
            lease_check(s, initial)
        s.fixture('drain')
        drained = ms(start)
        business = self.restart(count, original, target, point)
        s.stop()
        confirm_provider(s, retried, external)
        gate(s)
        if self.control is None:
            self.control = business
        require(self.control == business, 'Recovered outcome differs from uninterrupted control')
        self.result(outcome='pass', workers=count, due=due, audits_ms=audited, http_ms=http,
                    action_ms=action, drained_ms=drained, verified_ms=ms(start),
                    business_sha256=digest(json.dumps(business, sort_keys=True).encode()))

    def restart(self, count, original, target, point):
        s = self.s
        require(set(s.owned('worker', count)) == set(original), 'Worker lost before restart')
        s.call('restart', '-t', '2', 'worker')
        s.owned('worker', count)
        self.boots += count
        worker_ids(s, self.boots)
        confirm_claims(s, point, target)
        return s.fixture('verify')

    def twice(self, name, copy, **options):
        for count in (1, 2):
            self.case(f'{name}-{count}')
            self.resume(restore(self.s, copy), count, **options)

    def reject(self, copy, reason):
        s = self.s
        try:
            restore(s, copy, broken=reason == 'import')
            gate(s)
        except Rejected as error:
            require(str(error) == reason and not s.approved, 'Incorrect rejection')
            s.offline()
            self.result(outcome='rejected', reason=reason, write_service=False)
            return
        raise RuntimeError('Failed to reject corrupt copy')

    def failures(self, base):
        s = self.s
        truncated = self.private / 'truncated'
        truncated.write_bytes(base.read()[:int(base.path.stat().st_size * .85)])
        self.case('checksum')
        self.reject(Backup(truncated, base.sha, base.state, base.boundary), 'checksum')
        self.case('import')
        self.reject(Backup(truncated, digest(truncated.read_bytes()), base.state, base.boundary), 'import')
        for name, (phase, sql) in BAD.items():
            self.case(name)
            restore(s, base)
            s.sql(sql)
            self.reject(backup(s, self.private, name), phase)
        self.case('C3')
        restore(s, base)
        s.fixture('hosted-corrupt')
        self.reject(backup(s, self.private, 'C3'), 'cards')
        for name in ('D1-table', 'D1-match', 'D1-split'):
            self.case(name)
            restore(s, base)
            damage(s, name)
            self.reject(backup(s, self.private, name), 'cards')
        self.case('clean-after-rejections')
        self.resume(restore(s, base), 2)

    def variants(self, base):
        s = self.s
        for mode in ('lease', 'expired', 'retry'):
            self.case('source-' + mode)
            restore(s, base)
            if mode == 'retry':
                s.sql('UPDATE work_schedule SET failures=4' + PENDING)
            s.php('scripts/dr/inject.php', 'retry' if mode == 'retry' else 'lease')
            if mode == 'expired':
                s.sql('UPDATE work_schedule SET ready_at=work_time()-1' + PENDING)
            self.twice(mode, backup(s, self.private, mode))
        for point in BARRIERS:
            self.case(point)
            self.resume(restore(s, base), 2, point=point)

    def provider(self, base):
        s = self.s
        self.case('outage')
        restore(s, base)
        s.php('scripts/dr/inject.php', 'unavailable')
        require(attempts(s) == 'dr-topup|1|false\ndr-withdrawal|1|false', 'Outage did not leave pending transfers')
        count = s.sql(f"""SELECT count(*) FROM player_records WHERE kind='reconciliation'
            AND document::json->>'operation_id' IN {TARGET} AND document::json->>'event'='provider-unavailable'""")
        require(count == '2', 'Expected both outage events')
        pending = backup(s, self.private, 'pending')
        remote = provider_copy(s, self.private / 'remote')
        self.twice('external', pending, retried=True, external=remote)
        self.twice('unavailable', pending, retried=True)
        self.case('before-first-send')
        restore(s, base)
        s.php('scripts/dr/inject.php', 'timeout')
        remote = provider_copy(s, self.private / 'first-send', sent=True)
        self.twice('idempotent-send', base, external=remote)

    def marker(self, base):
        s = self.s
        self.case('boundary')
        restore(s, base)
        copy = backup(s, self.private, 'boundary')
        s.php('scripts/dr/inject.php', 'marker')
        lookup = "SELECT id, state FROM player_records WHERE kind='transfer' AND player_id='9999'"
        marker = s.sql(lookup)
        entry = s.sql("""SELECT id, document::json->>'sequence', document::json->'entry'->>'timestamp'
            FROM player_records WHERE kind='journal' AND document::json->'changes'->'9999' IS NOT NULL""")
        require(entry and len(entry.splitlines()) == 1, 'Expected one marker journal row')
        require(marker.endswith('|succeeded'), 'Marker did not commit')
        delay = ms(copy.boundary)
        start = restore(s, copy)
        require(not s.sql(lookup), 'Post-dump operation survived logical restore')
        s.record('rpo', marker=marker, posting=entry, missing=1, confirmed_ms=delay,
                 loss_window_ms=round((start-copy.boundary)*1000, 3))
        self.resume(start, 1)
        self.case('boundary-repeat')
        self.resume(restore(s, copy), 2)

    def hosted(self):
        s = self.s
        self.case('hosted-source')
        s.replace()
        s.php('scripts/initialize.php')
        initial = s.fixture('hosted-seed')
        gate(s)
        base = backup(s, self.private, 'hosted')
        for case, removal in {
            'C1': "player_records WHERE kind='profile' AND id='1001'",
            'C2-table': "game_tables WHERE id='table-dr-empty'",
            'C2-item': "catalog_records WHERE kind='item' AND id='dr-empty'",
            'C2-placement': "catalog_records WHERE kind='placement' AND document::json->>'item'='dr-empty'",
        }.items():
            self.case(case)
            restore(s, base)
            require(s.sql('DELETE FROM ' + removal + ' RETURNING 1') == '1', 'Expected one deleted row')
            self.reject(backup(s, self.private, case), 'catalog')
        self.case('C1-C2')
        start = restore(s, base)
        gate(s)
        audited = ms(start)
        checkpoint = s.fixture('owner')
        require(checkpoint == initial, 'Hosted checkpoint changed')
        target = count_claims(s, checkpoint)
        synchronize(s, 2)
        self.boots += 2
        worker_ids(s, self.boots)
        observe(s, "SELECT complete FROM settlement_jobs WHERE item_id='dr-pending'")
        drained = ms(start)
        s.stop()
        confirm_claims(s, None, target)
        proof = s.fixture('hosted-payout')
        s.record('payout_check', **proof)
        require(proof['match_id'] == target and proof['jobs'] == proof['receipts'] == proof['postings'] == 1,
                'Unexpected payout for guests')
        gate(s)
        s.fixture('hosted-seat')
        gate(s)
        self.result(outcome='hosted', workers=2, audits_ms=audited, drained_ms=drained, verified_ms=ms(start))

    def execute(self):
        s = self.s
        self.case('control')
        s.fixture('seed')
        base = backup(s, self.private, 'base')
        self.resume(time.monotonic(), 1)
        self.twice('mixed', base)
        self.variants(base)
        self.provider(base)
        self.marker(base)
        self.failures(base)
        self.case('paid-source')
        s.replace()
        s.php('scripts/initialize.php')
        s.fixture('paid')
        self.twice('paid', backup(s, self.private, 'paid'))
        self.hosted()


def main():
    require(os.getuid() != 0, 'Run as the non-root Compose user')
    os.umask(0o077)
    reports = ROOT / 'reports'
    reports.mkdir(exist_ok=True)
    report = Path(tempfile.mkdtemp(dir=reports, prefix='dr-'))
    print(report, flush=True)
    s = Stack(report)
    require(not s.call('ps', '-aq'), 'Project already exists')
    with tempfile.TemporaryDirectory(dir=ROOT.parent, prefix='.octane-dr-') as directory:
        filesystem = subprocess.check_output(['stat', '-f', '-c', '%T', directory]).strip()
        require(filesystem not in (b'tmpfs', b'ramfs'), 'Need persistent local storage')
        try:
            s.prepare()
            s.call('exec', '-T', '-u', s.user, 'tests', 'python3', '-B', 'scripts/dr/test_payout.py')
            s.record('payout_tests', passed=True)
            Exercise(s, Path(directory)).execute()
        finally:
            s.call('down', '--volumes', '-t', '2')
    s.record('complete')
    path = report / 'events.jsonl'
    summary = full(path, 'd1', report / 'matrix.json')
    require(summary['results'] == 39 and summary['verified_payouts'] == 24 and summary['rejected_cases'] == 15,
            'Incomplete recovery exercise')
    verify_controls(path, 'd1')
    print('All recovery scenarios passed.')


if __name__ == '__main__':
    main()
