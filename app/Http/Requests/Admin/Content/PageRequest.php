<?php

namespace App\Http\Requests\Admin\Content;

use App\Enums\PageKey;
use App\Rules\UploadedPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * AdminPageInput. The HTML is sanitized by ContentAdminService before saving. The contact page shows
 * the store's phone and address, so its text may be empty; only "about" has a picture.
 */
class PageRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $key = PageKey::from($this->route('key'));

        return [
            'title_ar' => ['required', 'string', 'max:150'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'content_ar' => [$key === PageKey::Contact ? 'nullable' : 'required', 'string', 'max:200000'],
            'content_en' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'image_path' => $key === PageKey::About ? ['sometimes', 'nullable', 'string', new UploadedPath('page')] : ['prohibited'],
            'is_visible' => ['sometimes', 'boolean'],
            'show_updated_at' => ['sometimes', 'boolean'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_desc_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_desc_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
