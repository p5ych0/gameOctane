"""Run in the tests container. Only the SQL controls need the isolated database."""
import json
from pathlib import Path
import subprocess
import tempfile
import unittest

from analyze import analyze
from faults import confirm_claims, count_claims, ORIGINAL_JOB, PAYOUT
from stack import Stack

MATCH = 'match-' + '0' * 32
OTHER = 'match-' + '1' * 32


class Observer(Stack):
    """Replace worker activity with deterministic lease counts and PostgreSQL sample rows."""
    def __init__(self, report):
        super().__init__(report)
        self.case = 'control'
        self.job = MATCH + '|table-dr-pending|f'
        self.claims = 1
        self.row = None

    def sql(self, statement):
        if statement == ORIGINAL_JOB:
            return self.job
        if statement == PAYOUT.replace(':match_id', f"'{MATCH}'"):
            return self.row
        if statement.startswith('SELECT CASE WHEN is_called'):
            return str(self.claims)
        if statement.lstrip().startswith('CREATE SEQUENCE dr_claims') and f"NEW.subject='{MATCH}'" in statement:
            return ''
        if statement.startswith('DROP FUNCTION dr_claim()'):
            return ''
        raise AssertionError('Unexpected measurement query')


class MeasurementTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        samples = Path(__file__).with_name('payout_samples.php')
        cls.rows = json.loads(subprocess.check_output(['php', str(samples)]))

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.stack = Observer(Path(self.directory.name))
        self.stack.row = self.rows[1]
        self.initial = dict(pending=MATCH, pending_complete=False)

    def event(self):
        log = self.stack.report / 'events.jsonl'
        return json.loads(log.read_text().splitlines()[-1])

    def test_correlations_exclude_foreign_postings(self):
        self.assertEqual(['0|1|1', '1|1|1', '2|1|1'], self.rows)

    def test_observed_count_survives_failure(self):
        for copies in (0, 2):
            with self.subTest(copies=copies):
                self.stack.row = self.rows[copies]
                target = count_claims(self.stack, self.initial)
                with self.assertRaisesRegex(RuntimeError, 'posting count'):
                    confirm_claims(self.stack, None, target)
                row = self.event()
                self.assertEqual(('payout', MATCH, copies, 1, 1, 1),
                                 tuple(row[k] for k in ('event', 'match_id', 'postings', 'claims', 'jobs', 'receipts')))

    def test_reclaim_and_restart_do_not_multiply_postings(self):
        for point, claims in ((None, 1), ('claimed', 2), ('committing', 2), ('committed', 1)):
            with self.subTest(point=point):
                self.stack.job = MATCH + '|table-dr-pending|f'
                target = count_claims(self.stack, self.initial)
                self.stack.claims = claims
                self.stack.job = OTHER + '|table-dr-pending|t'
                confirm_claims(self.stack, point, target)
                row = self.event()
                self.assertEqual((MATCH, claims, 1), (row['match_id'], row['claims'], row['postings']))

    def test_previously_paid_job_needs_no_claim(self):
        self.stack.case = 'paid-1'
        self.stack.job = MATCH + '|table-dr-pending|t'
        self.stack.claims = 0
        target = count_claims(self.stack, dict(pending=MATCH, pending_complete=True))
        confirm_claims(self.stack, None, target)
        self.assertEqual(1, self.event()['postings'])

    def test_reject_missing_ambiguous_or_changed_job(self):
        job = self.stack.job
        for rows in ('', job + '\n' + job.replace(MATCH, OTHER), job.replace(MATCH, OTHER),
                     job.replace('pending', 'other'), job[:-1] + 't'):
            with self.subTest(rows=rows), self.assertRaisesRegex(RuntimeError, 'payout target|Payout target'):
                self.stack.job = rows
                count_claims(self.stack, self.initial)

    def test_reject_invalid_checkpoint(self):
        for state in ({}, {'pending': MATCH}, dict(pending='bad', pending_complete=False)):
            with self.subTest(state=state), self.assertRaises(RuntimeError):
                count_claims(self.stack, state)

    def test_receipts_jobs_and_claims_are_checked_separately(self):
        for row, claims in (('1|0|1', 1), ('1|1|0', 1), ('1|1|1', 2)):
            with self.subTest(row=row, claims=claims):
                self.stack.claims = claims
                self.stack.row = row
                target = count_claims(self.stack, self.initial)
                with self.assertRaises(RuntimeError):
                    confirm_claims(self.stack, None, target)
                self.assertEqual(1, self.event()['postings'])


class AnalysisTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.log = Path(self.directory.name) / 'events.jsonl'
        counts = dict(match_id=MATCH, postings=1, receipts=1, jobs=1)
        self.rows = [
            dict(event='checkpoint', value=dict(pending=MATCH, pending_complete=False)),
            dict(event='payout_target', match_id=MATCH, already_paid=False),
            dict(event='workers'),
            dict(event='payout', source='player_records.journal', claims=2, **counts),
            dict(event='payout_check', **counts),
            dict(event='result', outcome='pass'),
            dict(event='complete'),
        ]
        self.write(self.log, self.rows)

    @staticmethod
    def write(path, rows):
        path.write_text(''.join(json.dumps(dict(case='claimed', **row)) + '\n' for row in rows))

    def test_reject_corrupted_copy_without_changing_original(self):
        copy = self.log.with_suffix('.copy')
        self.assertEqual(1, analyze(self.log)['verified_payouts'])
        for event, changes in (
                ('payout', dict(postings=2)), ('payout', dict(postings=True)), ('payout', dict(claims=1)),
                ('payout_check', dict(postings=0)), ('payout_check', dict(match_id=OTHER)),
                ('payout', dict(match_id=OTHER)), ('payout_target', dict(match_id=OTHER))):
            with self.subTest(event=event, changes=changes), self.assertRaises(ValueError):
                self.write(copy, [row | changes if row['event'] == event else row for row in self.rows])
                analyze(copy)
        self.assertEqual(1, analyze(self.log)['verified_payouts'])

    def test_reject_missing_duplicate_or_late_evidence(self):
        for i in range(len(self.rows)):
            with self.subTest(missing=i), self.assertRaises(ValueError):
                self.write(self.log, self.rows[:i] + self.rows[i+1:])
                analyze(self.log)
        for i in (1, 3, 4, 5, 6):
            with self.subTest(duplicate=i), self.assertRaises(ValueError):
                self.write(self.log, self.rows[:i+1] + self.rows[i:])
                analyze(self.log)
        self.rows[1], self.rows[2] = self.rows[2], self.rows[1]
        self.write(self.log, self.rows)
        with self.assertRaisesRegex(ValueError, 'chronology'):
            analyze(self.log)

    def test_historical_constant_is_not_measurement_evidence(self):
        self.write(self.log, [dict(event='payout', postings=1, claims=2), dict(event='complete')])
        with self.assertRaisesRegex(ValueError, 'historical'):
            analyze(self.log)


if __name__ == '__main__':
    unittest.main(verbosity=2)
