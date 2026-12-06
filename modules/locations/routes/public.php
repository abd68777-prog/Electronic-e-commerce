<?php

use Illuminate\Support\Facades\Route;
use Smartlife\Locations\Http\Public\Controllers\DistrictController;
use Smartlife\Locations\Http\Public\Controllers\GovernorateController;

Route::get('governorates', [GovernorateController::class, 'index'])
    ->name('governorates.index');

Route::get('governorates/{governorate}/districts', [DistrictController::class, 'index'])
    ->whereNumber('governorate')
    ->name('governorates.districts.index');
