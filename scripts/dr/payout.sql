SELECT
    (SELECT count(*) FROM player_records
     WHERE kind = 'journal' AND document::json #>> '{entry,type}' = 'settlement'
       AND document::json #>> '{entry,correlations,engine_id}' = 'cards'
       AND document::json #>> '{entry,correlations,instance_id}' = 'table-dr-pending'
       AND document::json #>> '{entry,correlations,match_id}' = target.id) AS postings,
    (SELECT count(*) FROM player_records
     WHERE kind = 'settlement' AND engine_id = 'cards'
       AND instance_id = 'table-dr-pending' AND match_id = target.id) AS receipts,
    (SELECT count(*) FROM settlement_jobs
     WHERE item_id = 'dr-pending' AND table_id = 'table-dr-pending'
       AND complete AND match_id = target.id) AS jobs
FROM (VALUES (CAST(:match_id AS text))) AS target(id)
