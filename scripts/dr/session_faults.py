"""Synthetic damage to a detached session after its host has paid out."""
from stack import require

TARGET = """FROM game_sessions s JOIN settlement_jobs j ON s.match_id=j.match_id
    JOIN game_tables t ON t.id=s.table_id
    WHERE j.complete AND j.item_id='dr-paid' AND j.table_id=t.id AND t.session_id IS NULL
      AND j.plan::json #>> '{match,session_id}'=s.id"""
OTHER = 'match-00000000000000000000000000000000'
MOVE = "table_id='table-dr-waiting'"
RENAME = f"match_id='{OTHER}'"


def damage(stack, case):
    # In the split case the original session ID and the original match still exist,
    # but neither row satisfies the previous composite join.
    statement = f"""WITH original AS (SELECT s.* {TARGET}),
        moved AS (
            UPDATE game_sessions SET {MOVE if case == 'D1-table' else RENAME}
            WHERE id IN (SELECT id FROM original) RETURNING id
        )"""
    if case == 'D1-split':
        statement += """
            INSERT INTO game_sessions (id, table_id, match_id, revision, checkpoint)
            SELECT 'split-session', 'table-dr-waiting', original.match_id, revision, checkpoint
            FROM original JOIN moved USING (id) RETURNING 1"""
    else:
        statement += ' SELECT 1 FROM moved'
    require(stack.sql(statement) == '1', 'Expected one detached paid session')
