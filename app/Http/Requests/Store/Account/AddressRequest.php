<?php

namespace App\Http\Requests\Store\Account;

use App\Models\Address;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * AddressInput for creating (POST, all required fields) or editing (PATCH, any subset;
 * `{is_default: true}` alone makes the address the default).
 */
class AddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isUpdate = $this->isMethod('PATCH');
        $present = $isUpdate ? ['sometimes', 'required'] : ['required'];

        // On edit, the district must still belong to the governorate, sent or stored.
        $governorateId = $this->input('governorate_id') ?? ($isUpdate ? $this->currentAddress()?->governorate_id : null);
        $districtTouched = ! $isUpdate || $this->hasAny(['governorate_id', 'district_id', 'district_other']);

        return [
            'label' => [...$present, 'string', 'max:60'],
            'governorate_id' => [...$present, 'integer', Rule::exists('governorates', 'id')],
            'district_id' => [
                'nullable', ...($districtTouched ? ['required_without:district_other'] : []), 'integer',
                Rule::exists('districts', 'id')->where('governorate_id', (int) $governorateId),
            ],
            'district_other' => ['nullable', ...($districtTouched ? ['required_without:district_id'] : []), 'string', 'max:120'],
            'address_line' => [...$present, 'string', 'max:255'],
            'lat' => [...$present, 'numeric', 'between:-90,90'],
            'lng' => [...$present, 'numeric', 'between:-180,180'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    private function currentAddress(): ?Address
    {
        return $this->user()->addresses()->find((int) $this->route('address'));
    }
}
