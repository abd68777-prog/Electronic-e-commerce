<?php

namespace App\Http\Requests\Admin\Catalog;

use App\Rules\AllowedImage;
use App\Services\Catalog\ProductImageService;
use App\Services\Media\ImageProcessor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /admin/products/{id}/images: images[] (jpeg, png or webp, 5 MB each) and option_value_id.
 */
class ProductImagesUploadRequest extends FormRequest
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
        return [
            'images' => ['required', 'array', 'min:1', 'max:'.ProductImageService::MAX_IMAGES],
            'images.*' => ['required', 'file', 'max:'.ImageProcessor::MAX_KILOBYTES, new AllowedImage],
            'option_value_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    public function images(): array
    {
        return array_values($this->file('images'));
    }

    public function optionValueId(): ?int
    {
        return $this->filled('option_value_id') ? (int) $this->input('option_value_id') : null;
    }
}
