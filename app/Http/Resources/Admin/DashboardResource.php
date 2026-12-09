<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dashboard, from DashboardService::summary().
 *
 * @property array{pending: array<string, int|null>, sales: array<string, mixed>|null} $resource
 */
class DashboardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'pending' => $this->resource['pending'],
            'sales' => $this->resource['sales'],
        ];
    }
}
