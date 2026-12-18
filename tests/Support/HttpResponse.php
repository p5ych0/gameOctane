<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

final readonly class HttpResponse
{
    public function __construct(public int $status, public array $data, public array $headers)
    {
    }
}
