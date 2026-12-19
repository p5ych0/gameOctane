<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use PDO;

function claimMonitor(PDO $db): void
{
    $db->exec('DROP TABLE IF EXISTS load_claims');
    $db->exec('CREATE TABLE load_claims(kind text,subject text,at_time timestamptz DEFAULT clock_timestamp())');
    $db->exec(<<<'SQL'
        CREATE OR REPLACE FUNCTION load_claim() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            INSERT INTO load_claims(kind,subject) VALUES (NEW.kind,NEW.subject);
            RETURN NULL;
        END;
        $$;
        DROP TRIGGER IF EXISTS load_claim ON work_schedule;
        CREATE TRIGGER load_claim AFTER UPDATE OF lease ON work_schedule FOR EACH ROW
            WHEN (NEW.lease IS NOT NULL AND NEW.lease IS DISTINCT FROM OLD.lease) EXECUTE FUNCTION load_claim();
        SQL);
}
