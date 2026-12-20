"""Check single-asset payouts in a completed DR log without contacting the database."""
import argparse
from collections import defaultdict
import json
from pathlib import Path
import re
import sys


def require(condition, message):
    if not condition:
        raise ValueError(message)


def one(events, name):
    rows = events[name]
    require(len(rows) == 1, f'Expected one {name} event, got {len(rows)}')
    return rows[0]


def count(row, name, expected):
    value = row.get(name)
    require(type(value) is int and value == expected,
            f"{row['case']} {row['event']}.{name}: expected {expected}, got {value!r}")


def check_case(case, events):
    result = one(events, 'result')
    require(result.get('outcome') in ('pass', 'hosted'), f'{case}: unexpected result')
    before = one(events, 'owner' if result['outcome'] == 'hosted' else 'checkpoint')
    target = one(events, 'payout_target')
    payout = one(events, 'payout')
    check = one(events, 'payout_check')
    workers = events['workers']
    require(workers and before['line'] < target['line'] < workers[0]['line']
            and workers[-1]['line'] < payout['line'] < check['line'] < result['line'],
            f'{case}: missing worker or invalid payout chronology')
    initial = before['value']
    match = initial.get('pending')
    require(isinstance(match, str) and re.fullmatch('match-[0-9a-f]{32}', match)
            and all(row.get('match_id') == match for row in (target, payout, check)),
            f'{case}: inconsistent payout match')
    paid = case.startswith('paid-')
    require(target.get('already_paid') is paid and initial.get('pending_complete') is paid,
            f'{case}: inconsistent initial payout state')
    count(payout, 'claims', 0 if paid else 2 if case in ('claimed', 'committing') else 1)
    for key in ('postings', 'receipts', 'jobs'):
        count(check, key, 1)
        count(payout, key, check[key])


def analyze(path):
    cases = defaultdict(lambda: defaultdict(list))
    completed = False
    with path.open() as file:
        for line, raw in enumerate(file, 1):
            require(not completed, 'Data after completion')
            row = json.loads(raw)
            case, event = row['case'], row['event']
            if event == 'payout':
                require(row.get('source') == 'player_records.journal',
                        f'{case}: historical or unmeasured payout, expected journal evidence')
            if event in ('checkpoint', 'owner', 'workers', 'payout_target', 'payout', 'payout_check', 'result'):
                cases[case][event].append(dict(row, line=line))
            completed = event == 'complete'
    require(completed, 'Incomplete DR journal')
    verified = 0
    for case, events in cases.items():
        if one(events, 'result').get('outcome') == 'rejected':
            require(set(events) == {'result'}, f'{case}: processing after rejection')
            continue
        check_case(case, events)
        verified += 1
    require(verified, 'No measured payouts')
    return {'verified_payouts': verified, 'rejected_cases': len(cases) - verified}


if __name__ == '__main__':
    sys.dont_write_bytecode = True
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--full', action='store_true', help='validate the entire exercise offline')
    parser.add_argument('--profile', choices=('c1-c4', 'd1'))
    parser.add_argument('journal', type=Path)
    args = parser.parse_args()
    if args.profile and not args.full:
        parser.error('--profile requires --full')
    try:
        if args.full:
            from exercise import full
            result = full(args.journal, args.profile or 'c1-c4')
        else:
            result = analyze(args.journal)
        print(json.dumps(result))
    except (KeyError, TypeError, ValueError, OSError, AttributeError) as error:
        sys.exit(f'DR analysis failed: {error}')
