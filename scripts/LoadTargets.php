<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tools;

use PDO;
use RuntimeException;

/** Check the same target IDs in the checkpoint, listing and seat index. */
final readonly class LoadTargets
{
    /** Both observers read the checkpoint and its seat index in one statement, with game_tables aliased as t. */
    public const string RELEASED = "t.document::jsonb->'seats' = '[]'::jsonb
        AND NOT EXISTS(SELECT 1 FROM table_seats WHERE table_id=t.id)";

    public function __construct(private PDO $db)
    {
    }

    public function initial(array $ids): array
    {
        return $this->capacities($ids, false);
    }

    public function verifyReleased(array $expected): void
    {
        ksort($expected, SORT_STRING);
        if ($this->capacities(array_keys($expected), true) !== $expected) {
            throw new RuntimeException('Released seat changed the original table capacity.');
        }
    }

    private function capacities(array $ids, bool $released): array
    {
        if ($ids === []) {
            throw new RuntimeException('Target table identifiers are missing.');
        }
        sort($ids, SORT_STRING);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->db->prepare("SELECT t.id, t.listing, t.document::json->'id' AS checkpoint_id,
            t.document::json #> '{config,allowed_players}' AS sizes, t.document::json->'seats' AS seats,
            (SELECT count(*)::integer FROM table_seats s WHERE s.table_id = t.id) AS occupied
            FROM game_tables t WHERE t.id IN ($marks)");
        $query->execute($ids);
        $capacities = [];
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            $capacities[$row['id']] = $this->capacity($row, $released);
        }
        ksort($capacities, SORT_STRING);
        if (array_keys($capacities) !== $ids) {
            throw new RuntimeException('Target table identifiers differ from the initial fixture.');
        }

        return $capacities;
    }

    private function capacity(array $row, bool $released): int
    {
        // Preserve JSON types. Text extraction would equate a quoted count with an integer.
        $listing = json_decode($row['listing'], false, 16, JSON_THROW_ON_ERROR);
        $id = json_decode($row['checkpoint_id'] ?? 'null', false, 4, JSON_THROW_ON_ERROR);
        $sizes = json_decode($row['sizes'] ?? 'null', false, 4, JSON_THROW_ON_ERROR);
        $seats = json_decode($row['seats'] ?? 'null', false, 64, JSON_THROW_ON_ERROR);
        $occupied = $row['occupied'];
        $capacity = is_array($sizes) && $sizes !== []
            && array_all($sizes, static fn (mixed $size): bool => is_int($size) && $size > 0)
            ? max($sizes) : null;
        if (
            $id !== $row['id'] || ($listing->id ?? null) !== $id
            || $capacity === null || $occupied > $capacity
            || !is_array($seats) || count($seats) !== $occupied || ($seats === []) !== $released
            || ($listing->data->occupied ?? null) !== $occupied
            || ($listing->freeSeats ?? null) !== $capacity - $occupied
        ) {
            throw new RuntimeException($released
                ? 'Released seat disagrees with the checkpoint or public listing.'
                : 'Invalid initial table capacity or occupancy.');
        }

        return $capacity;
    }
}
