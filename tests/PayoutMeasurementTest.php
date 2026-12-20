<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PayoutMeasurementTest extends TestCase
{
    public static function suites(): array
    {
        return [
            'PostgreSQL counts and claim observer' => ['MeasurementTest'],
            'independent journal analysis' => ['AnalysisTest'],
        ];
    }

    public function testFullExerciseEvidenceWithAssertionsDisabled(): void
    {
        $command = ['python3', '-B', '-O', 'scripts/dr/test_exercise.py'];
        $process = new Process($command, dirname(__DIR__));
        $status = $process->run();
        self::assertSame(0, $status, $process->getErrorOutput());
        self::assertStringContainsString('OK', $process->getErrorOutput());
    }

    #[DataProvider('suites')]
    public function testDisasterRecoveryObserver(string $suite): void
    {
        $process = new Process(['python3', '-B', 'scripts/dr/test_payout.py', $suite], dirname(__DIR__));
        $status = $process->run();
        self::assertSame(0, $status, $process->getErrorOutput());
        self::assertStringContainsString('OK', $process->getErrorOutput());
    }
}
