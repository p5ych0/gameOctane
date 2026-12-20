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

/** Only the isolated load runner enables commit timestamps and these probes. */
function lifecycleMonitor(PDO $db, bool $notify): void
{
    claimMonitor($db);
    $db->exec('DROP TABLE IF EXISTS load_created, load_finished;
        CREATE TABLE load_created(kind text, subject text, command_at timestamptz DEFAULT transaction_timestamp(),
            created_at timestamptz DEFAULT clock_timestamp(), PRIMARY KEY(kind, subject));
        CREATE TABLE load_finished(kind text, subject text, finished_at timestamptz DEFAULT clock_timestamp(),
            PRIMARY KEY(kind, subject))');
    $mode = $notify ? 'notify' : 'silent';
    $db->exec(<<<'SQL'
        CREATE OR REPLACE FUNCTION load_lifecycle() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                INSERT INTO load_finished(kind,subject)
                    SELECT kind,subject FROM load_created WHERE kind=OLD.kind AND subject=OLD.subject;
            ELSIF NEW.lease IS NULL AND NEW.ready_at <= work_time() THEN
                INSERT INTO load_created(kind,subject) VALUES (NEW.kind,NEW.subject) ON CONFLICT DO NOTHING;
                IF FOUND AND TG_ARGV[0] = 'notify' THEN
                    PERFORM pg_notify('load_due', '');
                END IF;
            END IF;
            RETURN NULL;
        END;
        $$;
        DROP TRIGGER IF EXISTS load_lifecycle ON work_schedule;
        SQL);
    $db->exec("CREATE TRIGGER load_lifecycle AFTER INSERT OR UPDATE OR DELETE ON work_schedule
        FOR EACH ROW EXECUTE FUNCTION load_lifecycle('$mode')");
}
