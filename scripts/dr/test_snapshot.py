"""Boundary and positive controls for recovery evidence, without Docker or stored journals."""
import hashlib
import unittest

from journal import Journal
from snapshot_rules import check_marker, check_result, check_snapshot, next_available


def sequence(**changes):
    return dict(last_value=8, is_called=True, seqstart=1, seqmin=1, seqmax=12,
                seqincrement=1, seqcache=1, seqcycle=False, seqtypid=20, log_cnt=2) | changes


class ArchiveTest(unittest.TestCase):
    def setUp(self):
        self.reader = Journal([])
        self.archive = dict(size=100, sha256=hashlib.sha256(b'copy').hexdigest())
        self.counts = {'game_tables': 1}
        self.hashes = {'game_tables': hashlib.sha256(b'row').hexdigest()}
        self.state = self.counts, self.hashes, sequence()
        self.reader.register_backup('first', self.archive, self.state)

    def test_reuse_ignores_only_physical_sequence_bookkeeping(self):
        second = dict(self.archive, boundary_ms=25)
        other = self.counts, self.hashes, sequence(log_cnt=0)
        self.reader.register_backup('repeat', second, other)
        self.reader.register_backup('repacked', dict(second, size=101, sha256=self.hashes['game_tables']), other)
        self.assertEqual(len(self.reader.archives), 2)
        self.assertEqual(self.reader.copies['repeat'], (second, other))

    def test_same_snapshot_with_inconsistent_file_size(self):
        with self.assertRaisesRegex(ValueError, 'backup.sha256.*size'):
            self.reader.register_backup('second', dict(self.archive, size=99), self.state)

    def test_same_file_size_with_inconsistent_logical_state(self):
        for state in [
            ({'game_tables': 2}, self.hashes, sequence()),
            (self.counts, {'game_tables': hashlib.sha256(b'other').hexdigest()}, sequence()),
            (self.counts, self.hashes, sequence(is_called=False)),
            (self.counts, self.hashes, sequence(seqmax=13)),
        ]:
            with self.subTest(state=state), self.assertRaisesRegex(ValueError, 'backup.sha256.*logical'):
                self.reader.register_backup('second', self.archive, state)


class SnapshotTest(unittest.TestCase):
    def setUp(self):
        self.check = Journal([]).check

    def test_digest_of_empty_json_list_in_both_directions(self):
        empty = hashlib.sha256(b'[]').hexdigest()
        populated = hashlib.sha256(b'["row"]').hexdigest()
        for n, digest in [(0, empty), (1, populated)]:
            check_snapshot(self.check, {'game_tables': n}, {'game_tables': digest}, sequence())
            with self.assertRaisesRegex(ValueError, 'game_tables.*empty'):
                check_snapshot(self.check, {'game_tables': 1 - n}, {'game_tables': digest}, sequence())

    def test_mixed_fixture_counts_include_other_record_kinds_but_no_extra_tables(self):
        result = dict(journal=19, tables=dict.fromkeys('abcde'))
        for count in (19, 25):
            check_result(self.check, dict(player_records=count, game_tables=5), result)
        for records, tables, field in [(18, 5, 'player_records'), (20, 4, 'game_tables'), (20, 6, 'game_tables')]:
            with self.subTest(field=field), self.assertRaisesRegex(ValueError, field):
                check_result(self.check, dict(player_records=records, game_tables=tables), result)

    def test_sequence_field_types(self):
        for key, value in sequence().items():
            invalid = (int(value), float(value)) if type(value) is bool else (True, float(value))
            for replacement in (*invalid, None, str(value)):
                with self.subTest(key=key, value=replacement), self.assertRaisesRegex(ValueError, 'snapshot.sequence'):
                    check_snapshot(self.check, {}, {}, sequence(**{key: replacement}))

    def test_sequence_storage_and_fixture_limits(self):
        for fields in [dict(seqmin=0), dict(seqmin=2), dict(seqmax=1), dict(seqmax=2**63),
                       dict(last_value=0), dict(last_value=13), dict(seqstart=0), dict(seqstart=13),
                       dict(seqcycle=True), dict(seqincrement=2), dict(seqcache=2), dict(log_cnt=-1),
                       dict(seqtypid=21, seqmax=2**15), dict(seqtypid=23, seqmax=2**31)]:
            with self.subTest(fields=fields), self.assertRaisesRegex(ValueError, 'snapshot.sequence'):
                check_snapshot(self.check, {}, {}, sequence(**fields))

    def test_last_available_number_and_exhaustion(self):
        for maximum in (12, 2**63 - 1):
            for called in (False, True):
                seq = sequence(last_value=maximum - int(called), seqmax=maximum, is_called=called)
                check_snapshot(self.check, {}, {}, seq)
                self.assertEqual(maximum, next_available(self.check, seq))
                check_marker(self.check, seq, f'entry|{maximum}|1')
            with self.assertRaisesRegex(ValueError, 'sequence exhausted'):
                next_available(self.check, sequence(last_value=maximum, seqmax=maximum))

    def test_marker_allows_gaps_but_cannot_precede_the_next_number_or_exceed_maximum(self):
        for called, lower in [(False, 8), (True, 9)]:
            seq = sequence(is_called=called)
            for number in (lower, lower + 2, seq['seqmax']):
                check_marker(self.check, seq, f'entry|{number}|1')
            for number in (lower - 1, seq['seqmax'] + 1, 2**63):
                with self.subTest(number=number), self.assertRaisesRegex(ValueError, 'rpo.posting'):
                    check_marker(self.check, seq, f'entry|{number}|1')


if __name__ == '__main__':
    unittest.main()
