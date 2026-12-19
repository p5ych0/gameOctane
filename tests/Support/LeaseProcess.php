<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use PDO;
use RuntimeException;

final class LeaseProcess
{
    private mixed $process;
    private mixed $pipe;

    public function __construct()
    {
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/slow-batch-worker.php', 'once'], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($this->process)) {
            throw new RuntimeException('Cannot start isolated worker.');
        }
        $this->pipe = $pipes[1];
    }

    public function finish(): array
    {
        stream_set_timeout($this->pipe, 70);
        $json = stream_get_contents($this->pipe);
        fclose($this->pipe);
        $code = proc_close($this->process);
        if ($code !== 0) {
            throw new RuntimeException('Worker failed: ' . $code . ' ' . $json);
        }

        return json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    }

    public function kill(): int
    {
        $pid = proc_get_status($this->process)['pid'];
        if (!proc_terminate($this->process, 9)) {
            throw new RuntimeException('SIGKILL failed.');
        }
        fclose($this->pipe);
        proc_close($this->process);

        return $pid;
    }

    public function cleanup(): void
    {
        if (is_resource($this->process)) {
            $this->kill();
        }
    }

    public static function await(PDO $db, string $query, int $seconds = 10): void
    {
        $until = microtime(true) + $seconds;
        do {
            if ((int) $db->query($query)->fetchColumn() > 0) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $until);
        throw new RuntimeException('Timed out awaiting isolated worker barrier.');
    }
}
