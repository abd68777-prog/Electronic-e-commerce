<?php

namespace App\Http\Resources\Admin;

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
            'rate' => $this->resource['rate'],
            'source' => $this->resource['source'],
            'updated_at' => $this->resource['updated_at'],
            'sp_today' => $this->resource['sp_today'],
            'is_stale' => $this->resource['is_stale'],
        ];
    }
}
