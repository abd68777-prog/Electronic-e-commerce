<?php

namespace App\Http\Requests\Store\ProductRequests;

use App\Rules\AllowedImage;
use App\Rules\MaxPixels;
use App\Services\Media\PrivateFileService;
use App\Support\Phone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * POST /product-requests: a picture or a description, and a phone when the account has none (as in
 * TraderApplicationRequest). The picture is re-encoded, so its size in pixels has a limit too.
 */
class CreateProductRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => Phone::normalize($this->input('phone'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'image' => ['bail', 'nullable', File::types(PrivateFileService::RECEIPT_TYPES)->max(PrivateFileService::RECEIPT_MAX_KB), new AllowedImage, new MaxPixels],
            'description' => ['nullable', 'required_without:image', 'string', 'max:500', 'not_regex:/<[^>]*>/'],
            'phone' => [Rule::requiredIf($this->user()->phone === null), 'nullable', 'string', 'max:20', 'regex:'.Phone::PATTERN, Rule::unique('users', 'phone')->ignore($this->user()->id)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'description.required_without' => __('customers.product_request_empty'),
            'phone.unique' => __('auth.phone_taken'),
        ];
    }
}
