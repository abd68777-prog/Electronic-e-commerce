<?php

namespace App\Http\Requests\Store\Orders;

use App\Services\Media\PrivateFileService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

/**
 * POST /orders/{number}/receipts: a new receipt, checked as at checkout.
 */
class UploadReceiptRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'receipt' => ['required', File::types(PrivateFileService::RECEIPT_TYPES)->max(PrivateFileService::RECEIPT_MAX_KB)],
        ];
    }
}
