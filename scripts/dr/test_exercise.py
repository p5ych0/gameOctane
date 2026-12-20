"""Fast, standalone controls. The runner also mutates a complete real journal."""
from io import BytesIO
import json
import unittest

from exercise import ExerciseLog
from journal import CLIENT, PSQL


class EvidenceTest(unittest.TestCase):
    def log(self, case, rows):
        stream = BytesIO()
        for i, row in enumerate(rows, 1):
            stream.write(json.dumps(dict(case=case, elapsed_ms=i, **row)).encode() + b'\n')
        stream.seek(0)
        log = ExerciseLog(stream)
        log.case = case
        return log

    def test_rejected_case_requires_exact_reason_and_false(self):
        row = dict(event='result', reason='catalog', write_service=False, outcome='rejected')
        fields = {k: v for k, v in row.items() if k != 'event'}
        self.log('C1', [row]).result(**fields)
        for change in (dict(write_service=0), dict(write_service=True), dict(reason='cards'),
                       dict(outcome='pass'), dict(event='workers')):
            with self.subTest(change=change), self.assertRaisesRegex(ValueError, 'C1.*result'):
                self.log('C1', [row | change]).result(**fields)

    def test_hosted_response_must_match_the_two_measurements(self):
        match = 'match-' + '1' * 32
        sql = dict(event='command', code=0, ms=0, args=['exec', '-T', 'postgres', 'sh', '-ec', PSQL])
        counts = dict(match_id=match, postings=1, jobs=1, receipts=1)
        response = dict(counts, balances=[[2990, 0], [3010, 0]])
        rows = [sql, sql, dict(event='payout', **counts, source='player_records.journal', claims=1),
                sql, dict(event='command', code=0, ms=0,
                          args=['exec', '-T', '-u', '5:5', 'tests', 'php', 'scripts/dr/fixture.php', 'hosted-payout']),
                dict(event='hosted-payout', value=response), dict(event='payout_check', **response)]

        def check(sample):
            ledger = self.log('C1-C2', sample)
            ledger.user = '5:5'
            ledger.payout(dict(pending=match, pending_complete=False), hosted=True)

        check(rows)
        for n, change in [(2, dict(postings=True)), (2, dict(claims=2)), (6, dict(receipts=0)),
                          (5, dict(value=dict(response, postings=2))), (6, dict(balances=[]))]:
            with self.subTest(n=n, change=change), self.assertRaisesRegex(ValueError, 'C1-C2.*payout'):
                check(rows[:n] + [rows[n] | change] + rows[n+1:])

    def test_reject_unexpected_service_and_wrong_import_exit(self):
        command = 'exec pg_restore -e --single-transaction -O -x' + CLIENT
        row = dict(event='command', args=['exec', '-T', 'postgres', 'sh', '-ec', command], code=1, ms=.1)
        self.log('import', [row]).pg(command, 1)
        for change in (dict(code=0), dict(code=True), dict(args=['up', 'worker'])):
            with self.subTest(change=change), self.assertRaisesRegex(ValueError, 'import.*command'):
                self.log('import', [row | change]).pg(command, 1)

    def test_fail_closed_without_echoing_input(self):
        for raw in (b'{', b'{"private":0,"private":1}', b'{"elapsed_ms":NaN}', b'{"case":"private"}'):
            with self.subTest(raw=raw), self.assertRaises(ValueError) as problem:
                ExerciseLog(BytesIO(raw)).validate(False)
            self.assertNotIn('private', str(problem.exception))

    def test_stopwatch_must_precede_the_next_command(self):
        ledger = self.log('mixed-1', [dict(event='command', ms=.9)])
        ledger.interval('start')
        self.assertAlmostEqual(.1, ledger.intervals['start'][1])

    def test_crash_requires_an_expired_lease_for_redelivery(self):
        ledger = self.log('claimed', [])
        ledger.drain_limit = 1
        ledger.schedule('-1|0|t', False)
        for due in ('', '1|0|t', '0|0|t', '-2|0|f', '-2|1|t', '-999999999|0|t'):
            with self.subTest(due=due), self.assertRaisesRegex(ValueError, 'claimed.*due'):
                ledger.schedule(due, False)


if __name__ == '__main__':
    unittest.main()
