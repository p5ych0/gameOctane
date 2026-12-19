<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Foundation\Http\FormRequest;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Assets;

final class WithdrawalRequest extends FormRequest
{
    public function rules(): array
    {
        $precision = (new Assets())->require(new AssetId('CHIP'))->unitsPerWhole;
        $maximum = intdiv(PHP_INT_MAX, $precision);

        return [
            'id' => 'required|string|max:128',
            'chips' => ['bail', 'required', new IntegerInput(), 'integer', 'min:1', 'max:' . $maximum],
        ];
    }
}
