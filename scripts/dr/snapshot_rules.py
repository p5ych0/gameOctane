"""Facts shared across observations of the isolated recovery fixtures."""
import hashlib
import json

# DatabaseDigest hashes the JSON list of ordered row strings, even for no rows.
EMPTY_TABLE = hashlib.sha256(json.dumps([]).encode()).hexdigest()
# PostgreSQL pg_type OIDs for bigint, smallint and integer sequence storage.
TYPE_MAX = {20: 2**63 - 1, 21: 2**15 - 1, 23: 2**31 - 1}


def logical(state):
    counts, hashes, sequence = state
    # Restoring an archive can change physical WAL bookkeeping only.
    return counts, hashes, {k: v for k, v in sequence.items() if k != 'log_cnt'}


def check_snapshot(check, counts, hashes, seq):
    for table, count in counts.items():
        check((count == 0) == (hashes[table] == EMPTY_TABLE),
              f'snapshot.{table} count and empty table digest disagree')
    check(isinstance(seq, dict), 'snapshot.sequence missing')
    for field in ('last_value', 'seqmax', 'seqmin', 'seqincrement', 'seqcache', 'seqstart', 'seqtypid', 'log_cnt'):
        check(type(seq.get(field)) is int, f'snapshot.sequence.{field} must be an integer')
    check(type(seq.get('is_called')) is bool, 'snapshot.sequence.is_called must be boolean')
    check(seq.get('seqcycle') is False and seq['seqincrement'] == seq['seqmin'] == seq['seqcache'] == 1,
          'snapshot.sequence invalid generator')
    check(0 <= seq['log_cnt'] <= TYPE_MAX[20], 'snapshot.sequence.log_cnt outside bigint range')
    check(seq['seqtypid'] in TYPE_MAX, 'snapshot.sequence.seqtypid invalid')
    check(seq['seqmin'] < seq['seqmax'] <= TYPE_MAX[seq['seqtypid']], 'snapshot.sequence.seqmax outside range')
    for key in ('last_value', 'seqstart'):
        check(seq['seqmin'] <= seq[key] <= seq['seqmax'], f'snapshot.sequence.{key} outside range')


def next_available(check, seq):
    number = seq['last_value']
    if seq['is_called']:
        check(seq['seqmax'] - number >= seq['seqincrement'], 'snapshot.sequence exhausted at seqmax')
        number += seq['seqincrement']
    return number


def check_marker(check, seq, posting):
    first = next_available(check, seq)
    token = posting.split('|')[1]
    # Other history consumers and rollbacks may have taken intervening numbers.
    check(len(token) <= len(str(seq['seqmax'])) and first <= int(token) <= seq['seqmax'],
          'rpo.posting sequence outside boundary allocation range')


def check_result(check, counts, value):
    # Journal entries are one record kind. MixedFixture creates precisely the
    # set of tables RecoveryHttp enumerates. Hosted recovery has its own gate.
    check(counts['player_records'] >= value['journal'], 'final player_records fewer than verify.journal')
    check(counts['game_tables'] == len(value['tables']), 'final game_tables count differs from verify.tables')
