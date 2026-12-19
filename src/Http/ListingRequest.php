<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Foundation\Http\FormRequest;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\Unit;

final class ListingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'limit' => 'sometimes|integer|between:1,100',
            'after' => ['sometimes', 'required', new IdentifierInput()],
            'room' => ['sometimes', 'required', new IdentifierInput()],
            'engine' => ['sometimes', 'required', new IdentifierInput()],
            'profile' => ['sometimes', 'required', new IdentifierInput()],
            'available' => 'sometimes|boolean',
            'freeSeats' => 'sometimes|integer|min:0',
            'entryAmount' => 'required_with:entryUnit|integer|min:0',
            'entryUnit' => 'required_with:entryAmount|in:whole_chips,half_chips',
        ];
    }

    public function filters(): ItemFilter
    {
        $data = $this->validated();

        return new ItemFilter(isset($data['room']) ? new RoomId($data['room']) : null,
            $data['engine'] ?? null, $data['profile'] ?? null, isset($data['available']) ? (bool) $data['available'] : null,
            isset($data['freeSeats']) ? (int) $data['freeSeats'] : null,
            isset($data['entryAmount']) ? (int) $data['entryAmount'] : null,
            isset($data['entryUnit']) ? Unit::from($data['entryUnit']) : null);
    }

    public function afterId(): ?ItemId
    {
        $value = $this->validated('after');

        return $value === null ? null : new ItemId($value);
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', 20);
    }
}
