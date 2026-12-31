<?php

namespace App\Http\Resources\Monitoring;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * SystemMetrics. Wraps the array of SystemMetrics::all(). A group that could not be read is null.
 */
class MetricsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'environment' => $this->resource['environment'],
            'server_time' => $this->resource['server_time'],
            'app' => $this->resource['app'],
            'database' => $this->resource['database'],
            'queue' => $this->resource['queue'],
            'scheduler' => $this->resource['scheduler'],
            'server' => $this->resource['server'],
            'backup' => $this->resource['backup'],
            'external' => $this->resource['external'],
        ];
    }
}
