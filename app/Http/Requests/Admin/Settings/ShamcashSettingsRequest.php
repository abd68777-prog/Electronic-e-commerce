<?php

namespace App\Http\Requests\Admin\Settings;

use App\Rules\UploadedPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ShamcashSettings. The instructions are plain text: tags are refused.
 */
class ShamcashSettingsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'account_number' => ['required', 'string', 'min:4', 'max:64'],
            'account_name' => ['required', 'string', 'min:2', 'max:100'],
            'qr_path' => ['nullable', 'string', new UploadedPath('shamcash_qr')],
            'instructions_ar' => ['nullable', 'string', 'max:1000', 'not_regex:/<[^>]*>/'],
            'instructions_en' => ['nullable', 'string', 'max:1000', 'not_regex:/<[^>]*>/'],
        ];
    }
}
