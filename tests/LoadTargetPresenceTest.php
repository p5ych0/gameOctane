<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tests\Support\HttpTestCase;
use P5ych0\GameOctane\Tools\LoadObservation;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

require_once dirname(__DIR__) . '/scripts/LoadObservation.php';

final class LoadTargetPresenceTest extends HttpTestCase
{
    public static function changes(): array
    {
        $target = 'Target table identifiers';
        $checkpoint = 'Released seat';
        $listing = 'UPDATE pg_temp.game_tables SET listing = jsonb_set(listing, ';
        $document = 'UPDATE pg_temp.game_tables SET document = jsonb_set(document::jsonb, ';

        return [
            'absent at baseline' => [true, 'DELETE FROM pg_temp.game_tables', $target],
            'quoted initial capacity' => [true, $listing . "'{freeSeats}', '\"1\"')", 'Invalid initial'],
            'missing after release' => [false, 'DELETE FROM pg_temp.game_tables', $target],
            'same count but replaced' => [false, "UPDATE pg_temp.game_tables SET id = 'table-other'", $target],
            'missing occupancy' => [false, "UPDATE pg_temp.game_tables SET listing = listing #- '{data,occupied}'", $checkpoint],
            'wrong capacity' => [false, "UPDATE pg_temp.game_tables SET listing = jsonb_set(listing, '{freeSeats}', '1')", $checkpoint],
            'quoted free count' => [false, $listing . "'{freeSeats}', '\"2\"')", $checkpoint],
            'quoted occupancy' => [false, $listing . "'{data,occupied}', '\"0\"')", $checkpoint],
            'different listing' => [false, $listing . "'{id}', '\"table-other\"')", $checkpoint],
            'different checkpoint' => [false, $document . "'{id}', '\"table-other\"')", $checkpoint],
            'changed roster capacity' => [false, $document . "'{config,allowed_players}', '[2,3]')", $checkpoint],
            'both capacities changed' => [false, $document . "'{config,allowed_players}', '[2,3]'),
                listing = jsonb_set(listing, '{freeSeats}', '3')", 'original table capacity'],
            'nonempty checkpoint' => [false, $document . "'{seats}', '[1]')", $checkpoint],
            'object instead of seats' => [false, $document . "'{seats}', '{}')", $checkpoint],
            'reinserted participant' => [false, "INSERT INTO pg_temp.table_seats VALUES ('table-target',1,'p','p1')", $checkpoint],
        ];
    }

    #[DataProvider('changes')]
    public function testEveryTargetMustSurviveRelease(bool $initial, string $change, string $error): void
    {
        $db = $this->app->unit->connection();
        $db->beginTransaction();
        try {
            $this->fixture($db);
            if ($initial) {
                $db->exec($change);
                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessage($error);
                new LoadObservation($db);

                return;
            }
            $observer = new LoadObservation($db);
            $this->release($db);
            $observer->sample();
            $observer->verify();
            $db->exec($change);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($error);
            $observer->verify();
        } finally {
            $db->rollBack();
        }
    }

    public static function idleChanges(): array
    {
        return [
            'seat number' => ["UPDATE pg_temp.table_seats SET seat_number=3 WHERE table_id='table-idle'"],
            'reservation' => ["UPDATE pg_temp.table_seats SET reservation_id='other' WHERE table_id='table-idle'"],
            'revision' => ["UPDATE pg_temp.game_tables SET revision=2 WHERE id='table-idle'"],
        ];
    }

    #[DataProvider('idleChanges')]
    public function testControlDigestIncludesTheWholeTableAndSeatRow(string $mutation): void
    {
        $db = $this->app->unit->connection();
        $db->beginTransaction();
        try {
            $this->fixture($db);
            $db->exec("ALTER TABLE pg_temp.table_seats ADD COLUMN reservation_id text;
                ALTER TABLE pg_temp.game_tables ADD COLUMN revision int DEFAULT 1;
                INSERT INTO pg_temp.copies VALUES ('idle','idle');
                INSERT INTO pg_temp.game_tables VALUES ('table-idle','{}','{}',1);
                INSERT INTO pg_temp.table_seats VALUES ('table-idle',2,'idle','p2',NULL)");
            $observer = new LoadObservation($db);
            $this->release($db);
            $observer->sample();
            $observer->verify();
            $db->exec($mutation);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Unaffected table state');
            $observer->verify();
        } finally {
            $db->rollBack();
        }
    }

    public function testDeleteEventDoesNotTimeAReleaseWhileTheSeatIsStillPresent(): void
    {
        $db = $this->app->unit->connection();
        $db->beginTransaction();
        try {
            $this->fixture($db);
            $db->exec("CREATE TEMP TABLE load_claims(kind text, subject text, at_time timestamptz)");
            $start = $db->query('SELECT clock_timestamp()::text')->fetchColumn();
            $observer = new LoadObservation($db);
            $db->exec("INSERT INTO pg_temp.load_done VALUES ('table-target')");
            $observer->sample();
            self::assertSame([], $observer->report($start)['samples']);
            $db->exec('DELETE FROM pg_temp.table_seats');
            $observer->sample();
            self::assertSame([], $observer->report($start)['samples']);
            $this->release($db);
            $db->exec("INSERT INTO pg_temp.table_seats VALUES ('table-target',1,'p','p1')");
            $observer->sample();
            self::assertSame([], $observer->report($start)['samples']);
            $db->exec('DELETE FROM pg_temp.table_seats');
            $observer->sample();
            $observer->verify();
            self::assertSame(['table-target'], array_column($observer->report($start)['samples'], 'id'));
        } finally {
            $db->rollBack();
        }
    }

    public function testZeroProgressPassMustLeaveEveryTargetIntact(): void
    {
        $db = $this->app->unit->connection();
        $db->beginTransaction();
        try {
            $this->fixture($db);
            $observer = new LoadObservation($db, true);
            $observer->verifyUnchanged();
            self::assertSame(['table-target'], $observer->expectedIds());
            $db->exec("UPDATE pg_temp.table_seats SET player_id='other'");
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Historical single pass changed table state');
            $observer->verifyUnchanged();
        } finally {
            $db->rollBack();
        }
    }

    private function release(PDO $db): void
    {
        $db->exec("DELETE FROM pg_temp.table_seats WHERE table_id='table-target';
            INSERT INTO pg_temp.load_done VALUES ('table-target') ON CONFLICT DO NOTHING;
            UPDATE pg_temp.game_tables SET document=jsonb_set(document::jsonb, '{seats}', '[]'),
                listing='{ \"id\": \"table-target\", \"freeSeats\": 2, \"data\": { \"occupied\": 0 } }' WHERE id='table-target'");
    }

    private function fixture(PDO $db): void
    {
        // Shadow the application's tables only on this connection and roll back all DDL.
        $db->exec("CREATE TEMP TABLE copies(item text, template text);
            INSERT INTO copies VALUES ('target','late');
            CREATE TEMP TABLE game_tables(id text, document text, listing jsonb);
            INSERT INTO game_tables VALUES ('table-target',
                '{ \"id\": \"table-target\", \"config\": { \"allowed_players\": [2] }, \"seats\": [1] }',
                '{ \"id\": \"table-target\", \"freeSeats\": 1, \"data\": { \"occupied\": 1 } }');
            CREATE TEMP TABLE table_seats(table_id text, seat_number int, player_id text, participation_id text);
            INSERT INTO table_seats VALUES ('table-target',1,'p','p1');
            CREATE TEMP TABLE load_done(id text PRIMARY KEY)");
    }
}
