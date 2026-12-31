<?php

namespace App\Http\Resources\Monitoring;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Health. Wraps the array of SystemHealth::report().
 */
class HealthResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->resource['status'],
            'environment' => $this->resource['environment'],
            'server_time' => $this->resource['server_time'],
            'checks' => $this->resource['checks'],
        ];
    }
}
