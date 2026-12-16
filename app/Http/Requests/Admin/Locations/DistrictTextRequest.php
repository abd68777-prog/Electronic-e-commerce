<?php

namespace App\Http\Requests\Admin\Locations;

use App\Support\DistrictName;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A district name a customer typed. Merging takes the governorate from the district.
 */
class DistrictTextRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:120', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && DistrictName::key($value) === '') {
                    $fail('validation.required')->translate();
                }
            }],
            'governorate_id' => $this->route('district') === null ? ['required', 'integer', Rule::exists('governorates', 'id')] : ['exclude'],
        ];
    }
}
