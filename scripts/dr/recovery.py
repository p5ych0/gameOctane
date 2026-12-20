"""Archive validation, physical replacement and repeatable offline gate."""
import json
import os
import time
from dataclasses import dataclass
from pathlib import Path

from stack import CLIENT, digest, ms, require


@dataclass(frozen=True)
class Backup:
    path: Path
    sha: str
    state: dict
    boundary: float

    def read(self):
        data = self.path.read_bytes()
        if self.sha != digest(data):
            raise Rejected('checksum')
        return data


class Rejected(Exception):
    """Only an observed recovery rejection may satisfy a negative case."""


def snapshot(stack):
    state = json.loads(stack.php('scripts/dr/audit.php', 'snapshot'))
    require(len(state['hashes']) == 15, 'Incomplete database digest')
    stack.record('snapshot', **state)
    return state


def backup(stack, directory, name):
    stack.offline()
    stack.isolated()
    state = snapshot(stack)
    start = time.monotonic()
    data = stack.pg('pg_dump -Fc' + CLIENT)
    path = directory / name
    with path.open('xb') as file:
        file.write(data)
        file.flush()
        os.fsync(file.fileno())
    copy = Backup(path, digest(data), state, start)
    duration = ms(start)
    archive = copy.read()
    require(b'history_sequence' in stack.pg('pg_restore -l', archive), 'Missing allocator')
    stack.pg('pg_restore -f /dev/null', archive)
    require(state == snapshot(stack), 'Database changed during dump')
    stack.record('backup', name=name, size=len(data), sha256=copy.sha, dump_ms=duration,
                 verified_ms=ms(start), boundary_ms=round((start-stack.started)*1000, 3))
    return copy


def logical(state):
    return {**state, 'sequence': {k: v for k, v in state['sequence'].items() if k != 'log_cnt'}}


def restore(stack, copy, broken=False):
    start = time.monotonic()
    stack.replace()
    try:
        data = copy.read()
    except Rejected:
        stack.record('checksum_mismatch', expected_sha256=copy.sha, actual_sha256=digest(copy.path.read_bytes()))
        raise
    importing = time.monotonic()
    command = 'pg_restore -e --single-transaction -O -x' + CLIENT
    if broken:
        error = stack.pg(command, data, expected=1)
        require(b'pg_restore: error:' in error and stack.empty(), 'Import was not rolled back')
        stack.record('import_rollback', empty=True, sha256=copy.sha)
        raise Rejected('import')
    stack.pg(command, data)
    stack.record('import', import_ms=ms(importing), sha256=copy.sha, age_ms=ms(copy.boundary))
    stack.isolated()
    state = snapshot(stack)
    require(logical(state) == logical(copy.state), 'Imported database differs from backup')
    stack.record('exact', old_log_cnt=copy.state['sequence']['log_cnt'], new_log_cnt=state['sequence']['log_cnt'])
    return start


def gate(stack):
    stack.approved = False
    stack.offline()
    stack.isolated()
    before = snapshot(stack)
    checks = []
    for _ in range(2):
        result = json.loads(stack.php('scripts/dr/audit.php', 'audit'))
        failure = result['failure']
        require(snapshot(stack) == before, 'Stage changed database')
        cli = stack.php('../gameLobby/integration/scripts/verify-restored.php', expected=int(failure is not None))
        if failure:
            expected = f'Restore rejected during {failure}: DomainException\n'
            require(cli.decode() == expected, 'Unsafe or mismatched CLI failure')
        else:
            require(cli.startswith(b'Restored sequence,'), 'Missing CLI success')
        stack.record('gate', cli=cli.decode().strip(), **result)
        require(snapshot(stack) == before, 'CLI changed database')
        checks.append(failure)
    stack.offline()
    require(checks[0] == checks[1], 'Nonrepeatable audit')
    if checks[0]:
        raise Rejected(checks[0])
    stack.approved = True
