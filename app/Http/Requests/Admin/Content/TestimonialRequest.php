<?php

namespace App\Http\Requests\Admin\Content;

use App\Models\Testimonial;
use App\Rules\UploadedPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * AdminTestimonialInput: every field is optional, but the review ends up with a text or a picture.
 * The city and the product alone are not enough (REQ22). The texts are plain: tags are refused.
 */
class TestimonialRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:60', 'not_regex:/<[^>]*>/'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60', 'not_regex:/<[^>]*>/'],
            'text' => ['sometimes', 'nullable', 'string', 'max:600', 'not_regex:/<[^>]*>/'],
            'image_path' => ['sometimes', 'nullable', 'string', new UploadedPath('testimonial')],
            'product_id' => ['sometimes', 'nullable', 'integer', Rule::exists('products', 'id')],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Checked together with the saved values, since a PATCH may send only one of them.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var Testimonial|null $testimonial */
            $testimonial = $this->route('testimonial');
            $text = $this->has('text') ? $this->input('text') : $testimonial?->text;
            $image = $this->has('image_path') ? $this->input('image_path') : $testimonial?->image_path;

            if (blank($text) && blank($image)) {
                $validator->errors()->add('text', __('content.testimonial_empty'));
            }
        }];
    }
}
