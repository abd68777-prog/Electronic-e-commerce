<?php

namespace App\Http\Requests\Admin\ProductRequests;

use App\Enums\ProductRequestStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /admin/product-requests/{id}: any status, from any status.
 */
class ProductRequestStatusRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(ProductRequestStatus::class)],
        ];
    }
}
