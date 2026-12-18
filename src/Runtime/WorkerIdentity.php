<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Runtime;

final readonly class WorkerIdentity
{
    public string $id;

    public function __construct()
    {
        $this->id = bin2hex(random_bytes(16));
    }
}
