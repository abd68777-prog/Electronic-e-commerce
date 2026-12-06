<?php

namespace Smartlife\Locations\Http\Public\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListGovernoratesRequest extends FormRequest
{
    public const FOR_DELIVERY = 'delivery';

    public const FOR_SIGNUP = 'signup';

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'for' => ['required', Rule::in([self::FOR_DELIVERY, self::FOR_SIGNUP])],
        ];
    }

    public function isForDelivery(): bool
    {
        return $this->validated('for') === self::FOR_DELIVERY;
    }
}
