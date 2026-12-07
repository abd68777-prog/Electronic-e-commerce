<?php

namespace App\Http\Requests\Store\Checkout;

use App\Enums\PaymentMethod;
use App\Services\Media\PrivateFileService;
use App\Support\Phone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * POST /orders: PlaceOrderRequest. The address is a saved address_id of the user, or the full
 * address fields; coordinates stay within Syria's rough bounds. A missing ShamCash receipt is
 * RECEIPT_REQUIRED from CheckoutService, not a field error.
 */
class PlaceOrderRequest extends FormRequest
{
    public const LAT_RANGE = [32, 37.5];

    public const LNG_RANGE = [35.5, 42.5];

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('customer_phone'))) {
            $this->merge(['customer_phone' => Phone::normalize($this->input('customer_phone'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $newAddress = $this->filled('address_id') ? ['exclude'] : ['required'];

        return [
            'idempotency_key' => ['required', 'uuid'],
            'quote_hash' => ['required', 'string', 'max:64'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'customer_name' => ['required', 'string', 'min:2', 'max:120'],
            'customer_phone' => ['required', 'string', 'max:20', 'regex:'.Phone::PATTERN],
            'address_id' => ['sometimes', 'nullable', 'integer', Rule::exists('addresses', 'id')->where('user_id', $this->user()->id)],
            'governorate_id' => [...$newAddress, 'integer', Rule::exists('governorates', 'id')],
            'district_id' => [
                ...($this->filled('address_id') ? ['exclude'] : []),
                'nullable', 'required_without:district_other', 'integer',
                Rule::exists('districts', 'id')->where('governorate_id', (int) $this->input('governorate_id')),
            ],
            'district_other' => [...($this->filled('address_id') ? ['exclude'] : []), 'nullable', 'required_without:district_id', 'string', 'min:2', 'max:120'],
            'address_line' => [...$newAddress, 'string', 'min:5', 'max:255'],
            'lat' => [...$newAddress, 'numeric', 'between:'.implode(',', self::LAT_RANGE)],
            'lng' => [...$newAddress, 'numeric', 'between:'.implode(',', self::LNG_RANGE)],
            'save_address' => ['sometimes', 'boolean'],
            'address_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'preferred_place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'receipt' => ['sometimes', 'nullable', File::types(PrivateFileService::RECEIPT_TYPES)->max(PrivateFileService::RECEIPT_MAX_KB)],
        ];
    }
}
