"""Alter related observations together so each individual copy or gate remains consistent."""


def changes(rows):
    def events(case, event, after=-1):
        return [i for i, row in enumerate(rows) if i > after and row['case'] == case and row['event'] == event]

    table, = events('D1-table', 'backup')
    match, = events('D1-match', 'backup')
    restored, = events('D1-match', 'import', match)
    identity = {'sha256': rows[table]['sha256']}
    yield 'D1-match.*backup.sha256', {match: identity, restored: identity}

    # The first import restores the clean source. Only the snapshots after
    # its exact comparison describe the altered database.
    start = events('D1-match', 'exact')[0]
    source = events('D1-table', 'snapshot', table)[0]
    digest = rows[source]['hashes']['game_sessions']
    yield 'D1-match.*game_sessions', {
        i: {'hashes': dict(rows[i]['hashes'], game_sessions=digest)}
        for i in events('D1-match', 'snapshot', start)
    }

    verify, = events('mixed-1', 'verify')
    final = events('mixed-1', 'snapshot', verify)
    for key in ('player_records', 'game_tables'):
        yield 'mixed-1.*' + key, {i: {'counts': rows[i]['counts'] | {key: 0}} for i in final}
    yield 'mixed-1.*sequence.*exhausted', {
        i: {'sequence': dict(rows[i]['sequence'], seqmax=rows[i]['sequence']['last_value'])} for i in final
    }

    marker, = events('boundary', 'rpo')
    key, _, stamp = rows[marker]['posting'].split('|')
    yield 'boundary.*rpo.posting', {marker: {'posting': f'{key}|1|{stamp}'}}

    # Non-empty counts isolate the verify-to-final-gate check from the
    # empty-table digest rule exercised by the two zero counts above.
    value = rows[verify]['value']
    for key, field, required in [('player_records', 'journal', value['journal']),
                                 ('game_tables', 'tables', len(value['tables']))]:
        yield f'mixed-1.*final {key}.*verify.{field}', {
            i: {'counts': rows[i]['counts'] | {key: required - 1}} for i in final
        }
