"""Independent invariants of the single-asset MixedFixture used in both profiles."""
import re

from journal import same, sha

READY = dict(ready=True, private_state_and_rng_equal=True, turn='1002', legal='fold')


def opening(check, seed, paid):
    balances = [[6380, 3600, 0], [6370, 3600, 50]] if paid else [[5190, 4800, 0], [5160, 4800, 50]]
    check(same(seed.get('balances'), balances), 'seed balances incorrect')
    check(seed.get('operations') == ['dr-topup', 'dr-withdrawal'] and seed.get('pending_complete') is paid,
          'seed transfer or payout state incorrect')
    check(same(seed.get('journal_count'), 15 if paid else 14) and sha(seed.get('journal_sha256'))
          and same(seed.get('history_rows'), 25 if paid else 23), 'seed journal or history invalid')
    tables = seed.get('tables')
    status = {'table-dr-active': 'running', 'table-dr-paused': 'paused', 'table-dr-paid': 'waiting',
              'table-dr-waiting': 'waiting', 'table-dr-pending': 'waiting' if paid else 'settling'}
    check(isinstance(tables, list) and len(tables) == len(status)
          and {t['id']: t['status'] for t in tables} == status, 'seed tables invalid')
    revisions = {t['id']: t['revision'] for t in tables}
    check(all(type(n) is int and n >= 0 for n in revisions.values()), 'seed table revision invalid')
    matches = [seed['paid'], seed['pending']]
    for key in ('active', 'paused'):
        game = seed[key]
        matches.append(game['match_id'])
        check(all(sha(game.get(f + '_sha256')) for f in ('match', 'rng', 'state')), f'seed {key} hashes')
        check(type(game.get('session_revision')) is int and game['session_revision'] >= 0
              and same(game.get('table_revision'), revisions['table-dr-' + key]), f'seed {key} revision')
    check(all(re.fullmatch('match-[a-f0-9]{32}', m) for m in matches) and len(set(matches)) == 4, 'seed match IDs')


def balances_by_player():
    owners = {}
    for owner, sign in [('1001', 1), ('1002', -1)]:
        units = {'dr-active': 20 * sign, 'dr-paid': -10 * sign, 'dr-pending': -10 * sign, 'dr-paused': None}
        movements = {'reserve': 5, 'settlement': 3, 'top-up-succeeded': 2 if sign == 1 else 1}
        movements.update({'expire': 1} if sign == 1 else {'withdrawal-hold': 1, 'withdrawal-succeeded': 1})
        owners[owner] = dict(net_units=units, movements=movements)
    return owners


def final_tables():
    tables = {}
    for name, seats in [('active', 0), ('paid', 0), ('pending', 0), ('waiting', 1), ('paused', 2)]:
        paused = name == 'paused'
        tables['dr-' + name] = dict(occupied=seats, accepting=not paused, status='paused' if paused else 'waiting')
    return tables
