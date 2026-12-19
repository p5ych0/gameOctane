<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use P5ych0\GameIntegration\Command\CommandKind;

final class CommandRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'id' => 'required|string|max:128',
            'target' => 'required|string|max:128',
            'kind' => ['required', Rule::enum(CommandKind::class)],
            'roomRevision' => ['nullable', new IntegerInput(), 'integer', 'min:0'],
            'itemRevision' => ['nullable', new IntegerInput(), 'integer', 'min:0'],
            'engineRevision' => ['nullable', new IntegerInput(), 'integer', 'min:0'],
            'sessionId' => 'nullable|string|max:128',
            'arguments' => 'present|array',
        ];
    }
}
