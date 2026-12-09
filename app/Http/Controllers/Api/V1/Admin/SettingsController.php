<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Settings\PaymentSettingsRequest;
use App\Http\Requests\Admin\Settings\ShamcashSettingsRequest;
use App\Http\Requests\Admin\Settings\StoreSettingsRequest;
use App\Http\Resources\Admin\PaymentSettingsResource;
use App\Http\Resources\Admin\ShamcashSettingsResource;
use App\Http\Resources\Admin\StoreSettingsResource;
use App\Services\SettingsAdminService;

/**
 * Store info, payment methods and the ShamCash account (settings.manage).
 */
class SettingsController extends Controller
{
    public function __construct(private readonly SettingsAdminService $settings) {}

    public function store(): StoreSettingsResource
    {
        return StoreSettingsResource::make($this->settings->store());
    }

    public function updateStore(StoreSettingsRequest $request): StoreSettingsResource
    {
        return StoreSettingsResource::make($this->settings->updateStore($request->validated()));
    }

    public function payments(): PaymentSettingsResource
    {
        return PaymentSettingsResource::make($this->settings->payments());
    }

    public function updatePayments(PaymentSettingsRequest $request): PaymentSettingsResource
    {
        return PaymentSettingsResource::make($this->settings->updatePayments([
            'cod' => $request->boolean('cod'),
            'shamcash' => $request->boolean('shamcash'),
        ]));
    }

    public function shamcash(): ShamcashSettingsResource
    {
        return ShamcashSettingsResource::make($this->settings->shamcash());
    }

    public function updateShamcash(ShamcashSettingsRequest $request): ShamcashSettingsResource
    {
        return ShamcashSettingsResource::make($this->settings->updateShamcash($request->validated()));
    }
}
