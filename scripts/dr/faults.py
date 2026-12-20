"""Transaction barriers and an independent copy of the two synthetic provider outcomes."""
from pathlib import Path
import re
import time

from stack import SQL, digest, ms, require

TARGET = "('dr-topup','dr-withdrawal')"
REMOTE = "SELECT * FROM provider_remote WHERE operation_id IN " + TARGET + " ORDER BY operation_id"
PENDING = " WHERE kind='settlement' AND subject=(SELECT match_id FROM settlement_jobs WHERE item_id='dr-pending')"
ORIGINAL_JOB = "SELECT match_id, table_id, complete FROM settlement_jobs WHERE item_id='dr-pending'"
PAYOUT = Path(__file__).with_name('payout.sql').read_text()
BARRIERS = {
    'claimed': (83001, 'BEFORE UPDATE ON work_schedule',
                "OLD.kind='settlement' AND OLD.lease IS NOT NULL AND OLD.lease=NEW.lease"),
    'committing': (83002, 'AFTER UPDATE ON settlement_jobs DEFERRABLE INITIALLY DEFERRED', 'NEW.complete'),
    'committed': (83003, None, None),
}


def observe(stack, sql, limit=25):
    start = time.monotonic()
    while ms(start) < 1000 * limit:
        if stack.sql(sql) == 't':
            return
        time.sleep(.1)
    raise RuntimeError(f'Barrier timed out after {limit}s')


def barrier(stack, point):
    key, event, condition = BARRIERS[point]
    if event:
        constraint = 'CONSTRAINT' if point == 'committing' else ''
        stack.sql(f"""
        CREATE FUNCTION dr_wait() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM pg_advisory_xact_lock({key});
            PERFORM pg_sleep(60);
            RETURN NEW;
        END $$;
        CREATE {constraint} TRIGGER dr_wait {event} FOR EACH ROW WHEN ({condition}) EXECUTE FUNCTION dr_wait();
        """)
    return f"SELECT EXISTS (SELECT FROM pg_locks WHERE locktype='advisory' AND granted AND objid={key})"


def boundary(stack):
    return stack.sql(f"""SELECT complete, (SELECT count(*) FROM work_schedule {PENDING} AND lease IS NOT NULL),
        (SELECT count(*) FROM player_records WHERE kind='journal' AND document::json->'entry'->'correlations'->>'match_id'
            = (SELECT match_id FROM settlement_jobs WHERE item_id='dr-pending') AND document::json->'entry'->>'type'='settlement'),
        (SELECT count(*) FROM player_records WHERE kind='journal'),
        (SELECT md5(string_agg(document,',' ORDER BY kind,id)) FROM player_records
            WHERE kind IN ('journal','account','reserve','settlement'))
        FROM settlement_jobs WHERE item_id='dr-pending'""")


def crash(stack, point):
    # Maintenance runs first and can release a hold. Observe settlement independently of that release.
    signal = barrier(stack, point)
    container, = stack.workers(1, point == 'committed')
    observe(stack, signal)
    before = boundary(stack)
    require(before.startswith('t|0|1|' if point == 'committed' else 'f|1|0|'), 'Wrong commit boundary')
    require(stack.sql(signal) == 't', 'Missed crash barrier')
    stack.call('kill', '-s', 'SIGKILL', 'worker')
    require(stack.inspect(container, '{{.State.ExitCode}}') == '137', 'Worker was not killed')
    # The sleeping backend can outlive its client. Terminate only the marked backend in this project.
    stack.sql("SELECT pg_terminate_backend(pid) FROM pg_locks WHERE locktype='advisory' AND granted AND objid="
              + str(BARRIERS[point][0]))
    observe(stack, signal.replace('SELECT EXISTS', 'SELECT NOT EXISTS'))
    require(boundary(stack) == before, 'Financial state changed on kill')
    if point != 'committed':
        stack.sql('DROP FUNCTION dr_wait() CASCADE')
        stack.sql('UPDATE work_schedule SET ready_at=work_time()-1' + PENDING)
    stack.record('killed', barrier=point, observed=before, exit=137, controlled_expiry=point != 'committed')


def attempts(stack):
    return stack.sql(f"""SELECT id, document::json->>'attempts',document::json->>'complete'
        FROM player_records WHERE kind='outbox' AND id IN {TARGET} ORDER BY id""")


def provider_copy(stack, path, sent=False):
    if not sent:
        stack.php('scripts/dr/inject.php', 'lost')
    data = stack.pg(SQL, f'COPY ({REMOTE}) TO STDOUT;'.encode())
    require(len(data.splitlines()) == 2 and attempts(stack) == 'dr-topup|1|false\ndr-withdrawal|1|false',
            'Expected two lost responses to pending operations')
    path.write_bytes(data)
    stack.record('lost', independent_sha256=digest(data), attempts=attempts(stack))
    return path, digest(data)


def attach(stack, external):
    path, expected = external
    data = path.read_bytes()
    require(digest(data) == expected and not stack.sql(REMOTE.replace('*', 'operation_id')), 'Remote boundary mismatch')
    stack.pg(SQL, b'COPY provider_remote FROM STDIN;\n' + data + b'\\.\n')
    # Even an INSERT ... ON CONFLICT that would otherwise be invisible increments this nontransactional counter.
    stack.sql("""
        CREATE SEQUENCE dr_resends;
        CREATE FUNCTION dr_send() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM nextval('dr_resends');
            RETURN NEW;
        END $$;
        CREATE TRIGGER dr_send BEFORE INSERT ON provider_remote FOR EACH ROW EXECUTE FUNCTION dr_send();
    """)
    stack.record('attach', independent_sha256=expected)


def confirm_provider(stack, retried, external):
    n = 2 if retried else 1
    counts = attempts(stack)
    require(counts == f'dr-topup|{n}|true\ndr-withdrawal|{n}|true', 'Unexpected dispatch attempts')
    reconciled = stack.sql(f"""SELECT count(DISTINCT document::json->>'operation_id') FROM player_records
        WHERE kind='operation_log' AND document::json->>'operation_id' IN {TARGET}
        AND document::json->>'event'='reconciling'""")
    require(reconciled == ('2' if retried else '0'), 'Missing status reconciliation')
    if external:
        data = stack.pg(SQL, f'COPY ({REMOTE}) TO STDOUT;'.encode())
        sent = stack.sql('SELECT CASE WHEN is_called THEN last_value ELSE 0 END FROM dr_resends')
        require(digest(data) == external[1] and sent == ('0' if retried else '2'),
                'Provider effect changed or was resent')
        stack.sql('DROP FUNCTION dr_send() CASCADE; DROP SEQUENCE dr_resends')
    stack.record('dispatch', counts=counts, reconciled=reconciled, resends=int(sent) if external else None)


def synchronize(stack, count):
    """Prove all workers reached claim in separate backends before releasing the race."""
    if count > 1:
        stack.call('exec', '-d', '-T', 'postgres', 'sh', '-ec',
                   'exec ' + SQL + ' -c "BEGIN; LOCK TABLE work_schedule IN SHARE MODE; '
                   'SELECT pg_advisory_xact_lock(83004); SELECT pg_sleep(60); COMMIT"')
        observe(stack, "SELECT EXISTS (SELECT FROM pg_locks WHERE locktype='advisory' AND granted AND objid=83004)")
    workers = stack.workers(count)
    if count > 1:
        observe(stack, f"""SELECT count(DISTINCT pid)={count} FROM pg_locks JOIN pg_stat_activity USING(pid)
            WHERE relation='work_schedule'::regclass AND NOT granted AND mode='RowExclusiveLock'
              AND query LIKE '%FOR UPDATE SKIP LOCKED%'""")
        stack.record('concurrent_claims', backends=count)
        stack.sql("SELECT pg_terminate_backend(pid) FROM pg_locks WHERE locktype='advisory' AND granted AND objid=83004")
    return workers


def worker_ids(stack, expected):
    end = time.monotonic() + 10
    while True:
        identities = stack.call('exec', '-T', 'tests', 'sh', '-ec',
                                 'if test -f reports/background-workers.txt; then cat reports/background-workers.txt; fi').split()
        if len(identities) >= expected:
            require(len(set(identities)) == len(identities) == expected, 'Unexpected worker identities')
            stack.record('boot', distinct=expected)
            return
        require(time.monotonic() < end, 'Workers failed to boot within 10s')
        time.sleep(.1)


def lease_check(stack, initial):
    # The first mixed run waits out a live lease. Do not alter any recorded time.
    deadline = int(initial.split('|')[0])
    end = time.monotonic() + 40
    samples = 0
    while time.monotonic() < end:
        row = stack.sql('SELECT work_time(), (SELECT ready_at||\'|\'||md5(lease) FROM work_schedule'
                        + PENDING + "), (SELECT complete FROM settlement_jobs WHERE item_id='dr-pending')")
        now, _, rest = row.partition('|')
        if int(now) >= deadline:
            require(samples > 0, 'Did not observe outstanding lease during processing')
            stack.record('lease_wait', samples=samples, ready_at=deadline, observed_at=int(now))
            return
        require(rest == initial + '|f', 'Lease lost before expiry')
        samples += 1
        time.sleep(.3)
    raise RuntimeError('Lease did not expire within 40 seconds')


def match_literal(target):
    # psql receives a script, including a trigger body. Only fixture-generated IDs are valid literals.
    require(isinstance(target, str) and re.fullmatch('match-[0-9a-f]{32}', target), 'Invalid payout match ID')
    return f"'{target}'"


def count_claims(stack, checkpoint):
    """Count lease changes for the pre-existing job only, independent of the journal."""
    target = checkpoint.get('pending')
    literal = match_literal(target)
    paid = checkpoint.get('pending_complete')
    require(type(paid) is bool, 'Missing payout status')
    rows = stack.sql(ORIGINAL_JOB).splitlines()
    require(len(rows) == 1, 'Missing or ambiguous payout target')
    require(rows[0] == target + '|table-dr-pending|' + ('t' if paid else 'f'), 'Payout target changed')
    stack.record('payout_target', match_id=target, already_paid=paid)
    stack.sql(f"""
        CREATE SEQUENCE dr_claims;
        CREATE FUNCTION dr_claim() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.kind='settlement' AND NEW.lease IS DISTINCT FROM OLD.lease AND NEW.lease IS NOT NULL
                AND NEW.subject={literal} THEN
                PERFORM nextval('dr_claims');
            END IF;
            RETURN NEW;
        END $$;
        CREATE TRIGGER dr_claim AFTER UPDATE ON work_schedule FOR EACH ROW EXECUTE FUNCTION dr_claim()
    """)
    return target


def confirm_claims(stack, point, target):
    try:
        claims = int(stack.sql('SELECT CASE WHEN is_called THEN last_value ELSE 0 END FROM dr_claims'))
        row = stack.sql(PAYOUT.replace(':match_id', match_literal(target)))
        postings, receipts, jobs = map(int, row.split('|'))
        stack.record('payout', source='player_records.journal', match_id=target, claims=claims,
                     postings=postings, receipts=receipts, jobs=jobs)
        # Only this single-asset fixture expects one journal entry per match.
        require(postings == 1, 'Unexpected posting count for the original payout')
        require(receipts == jobs == 1, 'Expected one receipt and one completed payout job')
        expected = 0 if stack.case.startswith('paid-') else 2 if point in ('claimed', 'committing') else 1
        require(claims == expected, 'Unexpected claim count for the original payout')
    finally:
        stack.sql('DROP FUNCTION dr_claim() CASCADE; DROP SEQUENCE dr_claims')
