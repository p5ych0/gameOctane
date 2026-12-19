<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Foundation\Http\FormRequest;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Assets;

final class WithdrawalRequest extends FormRequest
{
    public function rules(): array
    {
        $precision = (new Assets())->require(new AssetId('CHIP'))->unitsPerWhole;
        $maximum = intdiv(PHP_INT_MAX, $precision);

        return [
            'id' => ['required', new IdentifierInput()],
            'chips' => ['bail', 'required_without:units', 'missing_with:units', new IntegerInput(), 'integer', 'min:1', 'max:' . $maximum],
            'units' => ['bail', 'required_without:chips', 'missing_with:chips', new IntegerInput(), 'integer', 'min:1', 'max:' . PHP_INT_MAX],
        ];
    }

    public function amount(): Amount
    {
        $data = $this->validated();
        $chip = new AssetId('CHIP');

        return isset($data['units']) ? new Amount($chip, (int) $data['units']) : (new Assets())->whole($chip, (int) $data['chips']);
    }
}
