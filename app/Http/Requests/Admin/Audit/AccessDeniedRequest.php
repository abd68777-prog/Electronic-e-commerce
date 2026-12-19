<?php

namespace App\Http\Requests\Admin\Audit;

use App\Auth\Abilities;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/audit-logs/access-denied: the ability the "owner only" page needed, and optionally
 * the panel path that was opened.
 */
class AccessDeniedRequest extends FormRequest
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
            'ability' => ['required', 'string', Rule::in(Abilities::ALL)],
            'path' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:/^\//'],
        ];
    }
}
