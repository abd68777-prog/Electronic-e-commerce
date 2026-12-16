<?php

namespace App\Http\Requests\Admin\Locations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * governorate_id is required on GET /admin/districts and optional on /admin/districts/custom.
 */
class DistrictIndexRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'governorate_id' => [$this->routeIs('admin.districts.custom') ? 'sometimes' : 'required', 'integer'],
            'ignored' => ['sometimes', 'boolean'],
        ];
    }

    public function governorateId(): ?int
    {
        $id = $this->validated('governorate_id');

        return $id === null ? null : (int) $id;
    }
}
