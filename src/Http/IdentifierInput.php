<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;
use P5ych0\GamePlayer\Identity\OperationId;

/** Identifier syntax and byte limits are shared by the host's domain IDs. */
final readonly class IdentifierInput implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value)) {
            $fail('The :attribute must be a string.');

            return;
        }
        try {
            new OperationId($value);
        } catch (InvalidArgumentException $error) {
            $fail($error->getMessage());
        }
    }
}
