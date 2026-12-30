<?php

namespace App\Http\Requests\Admin\Media;

use App\Auth\Abilities;
use App\Rules\AllowedImage;
use App\Services\Media\ImageProcessor;
use App\Services\Media\UploadService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/uploads: file and purpose. The ability needed depends on the purpose.
 */
class UploadRequest extends FormRequest
{
    /**
     * Any one of the listed abilities allows the purpose.
     *
     * @var array<string, list<string>>
     */
    private const ABILITIES = [
        'editor' => [Abilities::PRODUCTS_MANAGE, Abilities::CONTENT_MANAGE],
        'category' => [Abilities::CATALOG_MANAGE],
        'brand' => [Abilities::CATALOG_MANAGE],
        'banner' => [Abilities::CONTENT_MANAGE],
        'page' => [Abilities::CONTENT_MANAGE],
        'testimonial' => [Abilities::CONTENT_MANAGE],
        'store_logo' => [Abilities::SETTINGS_MANAGE],
        'shamcash_qr' => [Abilities::SETTINGS_MANAGE],
    ];

    /** WebP holds 16383 pixels at most; a long phone screenshot can pass it, as reviews are never cropped. */
    private const MAX_TESTIMONIAL_HEIGHT = 16000;

    /**
     * An unknown purpose passes here and fails validation (422).
     */
    public function authorize(): bool
    {
        $purpose = $this->input('purpose');
        $abilities = is_string($purpose) ? (self::ABILITIES[$purpose] ?? null) : null;

        return $abilities === null || $this->user()->canAny($abilities);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.ImageProcessor::MAX_KILOBYTES, new AllowedImage, ...($this->input('purpose') === 'testimonial' ? ['dimensions:max_height='.self::MAX_TESTIMONIAL_HEIGHT] : [])],
            'purpose' => ['required', 'string', Rule::in(UploadService::PURPOSES)],
        ];
    }
}
