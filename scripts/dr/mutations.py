"""Negative controls run against a verified journal without writing to it."""
import json
import re
import tempfile
from pathlib import Path

from exercise import full
from snapshot_controls import changes as snapshot_changes


def changes(rows):
    def find(case, event):
        return next(i for i, row in enumerate(rows) if row['case'] == case and row['event'] == event)

    impossible = 2 * rows[-1]['elapsed_ms']
    yield 'boundary.*rpo', {find('boundary', 'rpo'): {'loss_window_ms': impossible}}
    yield 'lease-1.*lease_wait', {find('lease-1', 'lease_wait'): {'observed_at': 0, 'ready_at': 0}}
    yield 'lease-1.*due', {find('lease-1', 'result'): {'due': '999999999|0|t'}}
    for case, flags in [('control', '0|f'), ('lease-2', '0|t'), ('retry-1', '5|f')]:
        yield case + '.*due', {find(case, 'result'): {'due': '999999999|' + flags}}
    gate = find('control', 'gate')
    yield 'control.*durations', {gate: {'durations': dict(rows[gate]['durations'], catalog=impossible)}}
    yield 'mixed-1.*import', {find('mixed-1', 'import'): {'import_ms': impossible}}
    backup = next(i for i, row in enumerate(rows) if row['event'] == 'backup')
    yield 'backup times', {backup: {'verified_ms': impossible}}
    command = find('control', 'command')
    yield 'command duration', {command: {'ms': rows[command]['elapsed_ms']}}
    other = rows[find('paid-1', 'payout')]['match_id']
    for key, value in [('postings', 0), ('postings', 2), ('postings', True), ('claims', 1),
                       ('source', 'legacy'), ('match_id', other)]:
        yield 'claimed.*payout.' + key, {find('claimed', 'payout'): {key: value}}
    yield 'claimed.*receipts', {find('claimed', 'payout_check'): {'receipts': 2}}
    c1 = find('C1', 'result')
    yield 'C1.*write_service', {c1: {'write_service': True}}
    yield 'C1.*reason', {c1: {'reason': 'cards'}}
    hosted = find('C1-C2', 'hosted-payout')
    yield 'C1-C2.*hosted-payout', {hosted: {'value': dict(rows[hosted]['value'], postings=2)}}
    start = find('mixed-1', 'checkpoint')
    patch = {start: {'value': dict(rows[start]['value'], pending=other)}}
    for event in ('payout_target', 'payout', 'payout_check'):
        patch[find('mixed-1', event)] = {'match_id': other}
    yield 'mixed-1.*seed', patch


def encode(row):
    return json.dumps(row).encode() + b'\n'


def patched(lines, rows, controls):
    for reason, patch in controls:
        sample = lines.copy()
        for index, fields in patch.items():
            sample[index] = encode(rows[index] | fields)
        yield reason, sample


def copies(lines, rows):
    yield from patched(lines, rows, changes(rows))
    yield 'mixed-1.*scenario', [line for line, row in zip(lines, rows) if row['case'] != 'mixed-1']
    replacement = next(r for r in rows if r['case'] == 'S1' and r['event'] == 'result')
    sample = [line for line, row in zip(lines, rows) if row['case'] != 'C1']
    sample.insert(-1, encode(dict(replacement, case='S1-copy', elapsed_ms=rows[-1]['elapsed_ms'])))
    yield 'C1.*scenario', sample
    end = next(i for i, row in enumerate(rows) if row['case'] == 'C1' and row['event'] == 'result')
    gate = max(i for i, row in enumerate(rows) if row['case'] == 'C1' and row['event'] == 'gate')
    yield 'duplicate result for C1', lines[:end+1] + lines[end:]
    yield 'C1.*gate', lines[:gate] + lines[gate+1:]
    up = next(r for r in rows if r['event'] == 'command' and r['args'][0] == 'up' and 'worker' in r['args'])
    worker = encode(dict(up, case='C1', elapsed_ms=rows[end]['elapsed_ms']))
    yield 'C1.*command', lines[:end] + [worker] + lines[end:]
    yield 'incomplete.*complete', lines[:-1]
    yield 'invalid JSON', lines[:end] + [b'{\n'] + lines[end+1:]
    ordered = lines.copy()
    i, j = [next(k for k, row in enumerate(rows) if row['event'] == e) for e in ('payout', 'payout_check')]
    ordered[i], ordered[j] = (encode(dict(rows[a], elapsed_ms=rows[b]['elapsed_ms'])) for a, b in [(j, i), (i, j)])
    yield 'control.*payout', ordered
    yield 'after complete', lines + lines[-1:]


def verify_controls(path, profile):
    original = path.read_bytes()
    lines = original.splitlines(keepends=True)
    rows = list(map(json.loads, lines))
    verify_rejections(copies(lines, rows), profile, 30)
    if profile == 'd1':
        verify_rejections(patched(lines, rows, snapshot_changes(rows)), profile, 8)
    if original != path.read_bytes():
        raise RuntimeError('Modified original journal')


def verify_rejections(samples, profile, expected):
    with tempfile.TemporaryDirectory() as tmp:
        total = 0
        for total, (reason, sample) in enumerate(samples, 1):
            copy = Path(tmp) / f'control-{total}.jsonl'
            copy.write_bytes(b''.join(sample))
            try:
                full(copy, profile)
            except ValueError as exc:
                if not re.search(reason, str(exc)):
                    raise RuntimeError(f'Control {total} failed for the wrong reason') from exc
            else:
                raise RuntimeError(f'Accepted modified recovery evidence in control {total}')
    if total != expected:
        raise RuntimeError('Missing recovery controls')
