<?php

namespace App\Http\Requests\Admin\Content;

use App\Enums\BannerLinkType;
use App\Models\Banner;
use App\Rules\UploadedPath;
use App\Support\LocalTime;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * AdminBannerInput: the Arabic images are required on create, every field is optional on edit.
 * link_target is checked against the link type sent, or the banner's current one.
 */
class BannerRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Banner|null $banner */
        $banner = $this->route('banner');
        $present = $banner ? ['sometimes', 'required'] : ['required'];
        $type = BannerLinkType::tryFrom((string) $this->input('link_type')) ?? $banner?->link_type ?? BannerLinkType::None;

        $target = match ($type) {
            BannerLinkType::Product => ['required', 'integer', Rule::exists('products', 'id')],
            BannerLinkType::Category => ['required', 'integer', Rule::exists('categories', 'id')],
            BannerLinkType::Brand => ['required', 'integer', Rule::exists('brands', 'id')],
            BannerLinkType::Url => ['required', 'string', 'max:255', 'url:https'],
            BannerLinkType::None => ['nullable'],
        };

        $linkChanges = $this->has('link_type') || $this->has('link_target') || ! $banner;

        return [
            'image_desktop_ar' => [...$present, 'string', new UploadedPath('banner')],
            'image_mobile_ar' => [...$present, 'string', new UploadedPath('banner')],
            'image_desktop_en' => ['sometimes', 'nullable', 'string', new UploadedPath('banner')],
            'image_mobile_en' => ['sometimes', 'nullable', 'string', new UploadedPath('banner')],
            'link_type' => ['sometimes', Rule::enum(BannerLinkType::class)],
            'link_target' => $linkChanges && $type !== BannerLinkType::None ? $target : ['sometimes', 'nullable'],
            'alt_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'alt_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /**
     * The dates are checked together with the saved ones, since a PATCH may send only one of them.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['starts_at', 'ends_at'])) {
                return;
            }

            /** @var Banner|null $banner */
            $banner = $this->route('banner');
            $startsAt = $this->has('starts_at') ? LocalTime::toUtc($this->input('starts_at')) : $banner?->starts_at;
            $endsAt = $this->has('ends_at') ? LocalTime::toUtc($this->input('ends_at')) : $banner?->ends_at;

            if ($startsAt !== null && $endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt)) {
                $validator->errors()->add('ends_at', __('content.banner_ends_before_starts'));
            }
        }];
    }
}
