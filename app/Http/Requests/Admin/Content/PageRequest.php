<?php

namespace App\Http\Requests\Admin\Content;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * AdminPageInput. The HTML is sanitized by ContentAdminService before saving.
 */
class PageRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title_ar' => ['required', 'string', 'max:150'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'content_ar' => ['required', 'string', 'max:200000'],
            'content_en' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_desc_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_desc_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
