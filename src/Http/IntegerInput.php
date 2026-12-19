<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Restrict the input type before Laravel checks integer syntax and range. */
final readonly class IntegerInput implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_int($value) && !is_string($value)) {
            $fail('The :attribute must be an integer or an integer string.');
        }
    }
}
