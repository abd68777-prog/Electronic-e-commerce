<?php

namespace App\Http\Requests\Admin\Settings;

use App\Support\LocalTime;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * AnnouncementSettings (the whole group; a field left out takes its default). The texts are plain:
 * tags are refused.
 */
class AnnouncementSettingsRequest extends FormRequest
{
    private const NO_TAGS = 'not_regex:/<[^>]*>/';

    private const COLOR = 'regex:/^#[0-9A-Fa-f]{6}\z/';

    /**
     * A path inside the store (exactly one leading slash) or an http(s) address, without spaces,
     * control characters or backslashes: browsers read "/\host" as "//host".
     */
    private const LINK = '~^(/(?!/)|https?://[^/\s\\\\\x00-\x1F\x7F])[^\s\\\\\x00-\x1F\x7F]*\z~i';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // Sent on its own, badge_ar still belongs to a badge that is visible by default.
        $needsBadge = $this->has('badge_visible') ? $this->boolean('badge_visible') : $this->has('badge_ar');

        return [
            'is_active' => ['sometimes', 'boolean'],
            'messages' => ['sometimes', 'array', 'list', 'max:10'],
            'messages.*' => ['array'],
            'messages.*.text_ar' => ['required', 'string', 'max:200', self::NO_TAGS],
            'messages.*.text_en' => ['nullable', 'string', 'max:200', self::NO_TAGS],
            'messages.*.link' => ['nullable', 'string', 'max:500', 'regex:'.self::LINK],
            'badge_visible' => ['sometimes', 'boolean'],
            'badge_ar' => [Rule::requiredIf($needsBadge), 'nullable', 'string', 'max:30', self::NO_TAGS],
            'badge_en' => ['nullable', 'string', 'max:30', self::NO_TAGS],
            'background_color' => ['sometimes', 'string', self::COLOR],
            'text_color' => ['sometimes', 'string', self::COLOR],
            'speed' => ['sometimes', 'integer', 'between:10,100'],
            'gap' => ['sometimes', 'integer', 'between:20,300'],
            'direction' => ['sometimes', Rule::in(['to_right', 'to_left'])],
            'pause_on_hover' => ['sometimes', 'boolean'],
            'closable' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['starts_at', 'ends_at'])) {
                return;
            }

            $startsAt = LocalTime::toUtc($this->input('starts_at'));
            $endsAt = LocalTime::toUtc($this->input('ends_at'));

            if ($startsAt !== null && $endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt)) {
                $validator->errors()->add('ends_at', __('content.banner_ends_before_starts'));
            }
        }];
    }
}
