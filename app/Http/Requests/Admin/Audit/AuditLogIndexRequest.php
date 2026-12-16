<?php

namespace App\Http\Requests\Admin\Audit;

use App\Enums\AuditKind;
use App\Enums\AuditType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /admin/audit-logs and its export: actor (a user id), type, kind, q (the item's name) and
 * from/to as Damascus dates; page and per_page for the list.
 */
class AuditLogIndexRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'actor' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'type' => ['sometimes', 'nullable', Rule::enum(AuditType::class)],
            'kind' => ['sometimes', 'nullable', Rule::enum(AuditKind::class)],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array{actor?: int, type?: string, kind?: string, q?: string, from?: string, to?: string}
     */
    public function filters(): array
    {
        return array_filter($this->safe()->only(['actor', 'type', 'kind', 'q', 'from', 'to']), fn (mixed $value) => $value !== null);
    }
}
