<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Monitoring\HealthResource;
use App\Http\Resources\Monitoring\MetricsResource;
use App\Services\Monitoring\SystemHealth;
use App\Services\Monitoring\SystemMetrics;
use Illuminate\Http\JsonResponse;

/**
 * For the developers' monitoring (MON1): is the API healthy, and the numbers for their dashboard.
 */
class HealthController extends Controller
{
    public function show(SystemHealth $health): JsonResponse
    {
        return HealthResource::make($health->report())->response()->header('Cache-Control', 'no-store');
    }

    public function metrics(SystemMetrics $metrics): JsonResponse
    {
        return MetricsResource::make($metrics->all())->response()->header('Cache-Control', 'no-store');
    }
}
