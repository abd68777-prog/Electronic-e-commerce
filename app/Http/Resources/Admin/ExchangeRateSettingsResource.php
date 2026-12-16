<?php

namespace App\Http\Resources\Admin;

use App\Models\ExchangeRateChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ExchangeRateSettings: the owner's choice, the rate in use and the last SP Today reading.
 *
 * @property array<string, mixed> $resource
 */
class ExchangeRateSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'mode' => $this->resource['mode'],
            'manual_rate' => $this->resource['manual_rate'],
            'margin_pct' => $this->resource['margin_pct'],
            'min_rate' => $this->resource['min_rate'],
            'max_rate' => $this->resource['max_rate'],
            'rate' => $this->resource['rate'],
            'source' => $this->resource['source'],
            'updated_at' => $this->resource['updated_at'],
            'sp_today' => $this->resource['sp_today'],
            'rejected' => $this->resource['rejected'],
            'is_stale' => $this->resource['is_stale'],
            'history' => $this->resource['history']->map(fn (ExchangeRateChange $change) => [
                'rate' => $change->rate,
                'source' => $change->source,
                'actor' => $change->actor === null ? null : ['id' => $change->actor->id, 'name' => $change->actor->name],
                'created_at' => $change->created_at->toIso8601ZuluString(),
            ])->all(),
        ];
    }
}
