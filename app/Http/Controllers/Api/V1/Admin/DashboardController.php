<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Dashboard\DashboardRequest;
use App\Http\Resources\Admin\DashboardResource;
use App\Services\DashboardService;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardService $dashboard) {}

    public function show(DashboardRequest $request): DashboardResource
    {
        return DashboardResource::make($this->dashboard->summary(
            $request->user(),
            $request->period(),
            $request->validated('from'),
            $request->validated('to'),
        ));
    }
}
