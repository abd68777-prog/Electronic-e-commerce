<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ApiException;
use App\Exceptions\ExchangeRateUnavailable;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Settings\ExchangeRateSettingsRequest;
use App\Http\Requests\Admin\Settings\PaymentSettingsRequest;
use App\Http\Requests\Admin\Settings\ShamcashSettingsRequest;
use App\Http\Requests\Admin\Settings\StoreSettingsRequest;
use App\Http\Resources\Admin\ExchangeRateSettingsResource;
use App\Http\Resources\Admin\PaymentSettingsResource;
use App\Http\Resources\Admin\ShamcashSettingsResource;
use App\Http\Resources\Admin\StoreSettingsResource;
use App\Services\ExchangeRateService;
use App\Services\SettingsAdminService;

/**
 * Store info, payment methods, the ShamCash account and the exchange rate (settings.manage).
 */
class SettingsController extends Controller
{
    public function __construct(private readonly SettingsAdminService $settings, private readonly ExchangeRateService $rates) {}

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

    public function exchangeRate(): ExchangeRateSettingsResource
    {
        return ExchangeRateSettingsResource::make($this->rates->state());
    }

    public function updateExchangeRate(ExchangeRateSettingsRequest $request): ExchangeRateSettingsResource
    {
        return ExchangeRateSettingsResource::make($this->rates->update($request->validated()));
    }

    /**
     * Reads SP Today now, applying even a large change (the owner is looking at it).
     */
    public function refreshExchangeRate(): ExchangeRateSettingsResource
    {
        try {
            $this->rates->fetch(force: true);
        } catch (ExchangeRateUnavailable $exception) {
            report($exception);

            throw ApiException::make('EXCHANGE_RATE_UNAVAILABLE', 502);
        }

        return ExchangeRateSettingsResource::make($this->rates->state());
    }
}
