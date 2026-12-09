<?php

namespace App\Http\Requests\Admin\Dashboard;

use App\Services\DashboardService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * GET /admin/dashboard: period (month by default, as in the contract); custom needs from and to,
 * Damascus dates at most 366 days apart.
 */
class DashboardRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'period' => ['sometimes', Rule::in(DashboardService::PERIODS)],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->period() !== 'custom' || $validator->errors()->isNotEmpty()) {
                return;
            }

            $days = Carbon::parse($this->input('from'))->diffInDays(Carbon::parse($this->input('to'))) + 1;
            if ($days > DashboardService::MAX_DAYS) {
                $validator->errors()->add('to', __('validation.dashboard_range', ['days' => DashboardService::MAX_DAYS]));
            }
        }];
    }

    public function period(): string
    {
        return (string) ($this->input('period') ?? 'month');
    }
}
