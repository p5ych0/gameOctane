<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use P5ych0\GameOctane\Tools\LoadTrace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__) . '/scripts/LoadTrace.php';

final class LoadTraceTest extends TestCase
{
    private const array EVENTS = [
        'command_at' => '1',
        'created_at' => '2',
        'enqueued_at' => '3',
        'claimed_at' => '5',
        'assigned_at' => '6',
        'started_at' => 7.0,
        'effect_at' => '8',
        'committed_at' => '9',
        'returned_at' => 12.0,
        'observed_at' => '11',
    ];

    public function testObservationMayPrecedeHandlerReturnButNotCommit(): void
    {
        $sample = LoadTrace::timing(self::EVENTS, null);
        self::assertEquals(2000, $sample['creation_ms']);
        self::assertEquals(3000, $sample['queue_ms']);
        self::assertEquals(1000, $sample['dispatch_ms']);
        self::assertEquals(5000, $sample['handler_ms']);
        self::assertEquals(2000, $sample['observer_ms']);
        self::assertEquals(6000, $sample['commit_ms']);
        self::assertEquals(8000, $sample['commit_observed_ms']);
        $burst = LoadTrace::timing(self::EVENTS, 4.0);
        self::assertEquals(3000, $burst['queue_ms']);
        self::assertEquals(2000, $burst['assignment_ms']);
        self::assertEquals(7000, $burst['commit_observed_ms']);
    }

    public static function invalid(): array
    {
        return [
            ['observed_at', '8'],
            ['committed_at', null],
            ['assigned_at', '4'],
            ['started_at', '5'],
            ['returned_at', '8'],
            ['effect_at', '10'],
        ];
    }

    #[DataProvider('invalid')]
    public function testInconsistentTimingFailsTheRun(string $field, ?string $value): void
    {
        $this->expectException(RuntimeException::class);
        LoadTrace::timing([$field => $value] + self::EVENTS, null);
    }
}
