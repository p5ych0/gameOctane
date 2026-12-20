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
        $this->checkPython(['-O', 'scripts/dr/test_exercise.py']);
    }

    public function testSnapshotEvidenceWithAssertionsDisabled(): void
    {
        $this->checkPython(['-O', 'scripts/dr/test_snapshot.py']);
    }

    #[DataProvider('suites')]
    public function testDisasterRecoveryObserver(string $suite): void
    {
        $this->checkPython(['scripts/dr/test_payout.py', $suite]);
    }

    private function checkPython(array $arguments): void
    {
        $process = new Process(['python3', '-B', ...$arguments], dirname(__DIR__));
        $status = $process->run();
        self::assertSame(0, $status, $process->getErrorOutput());
        self::assertStringContainsString('OK', $process->getErrorOutput());
    }
}
