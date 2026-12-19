<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Foundation\Http\FormRequest;
use P5ych0\GamePlayer\History\HistoryCursor;
use P5ych0\GamePlayer\History\HistoryQuery;

final class HistoryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'limit' => 'sometimes|integer|between:1,1000',
            'afterTime' => 'required_with:afterSequence|integer|min:1',
            'afterSequence' => 'required_with:afterTime|integer|min:1',
            'from' => 'sometimes|integer|min:1',
            'until' => 'sometimes|integer|min:1',
            'type' => ['sometimes', 'required', new IdentifierInput()],
            'engine' => ['sometimes', 'required', new IdentifierInput()],
            'match' => ['sometimes', 'required', new IdentifierInput()],
            'profile' => ['sometimes', 'required', new IdentifierInput()],
            'asset' => ['sometimes', 'required', new IdentifierInput()],
        ];
    }

    public function filters(): HistoryQuery
    {
        $data = $this->validated();
        $cursor = isset($data['afterTime']) ? new HistoryCursor((int) $data['afterTime'], (int) $data['afterSequence']) : null;

        return new HistoryQuery((int) ($data['from'] ?? 1), (int) ($data['until'] ?? PHP_INT_MAX),
            $data['type'] ?? null, $data['engine'] ?? null, $data['match'] ?? null,
            $data['profile'] ?? null, $data['asset'] ?? null, (int) ($data['limit'] ?? 50), $cursor);
    }
}
