<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Validation\ValidationException;

/**
 * The store's settings in the panel: store info, payment methods and the ShamCash account, kept
 * by SettingsService. Each PUT replaces the whole group (fields not sent become empty). At least
 * one payment method stays on, and ShamCash can be turned on only once its account is saved.
 */
class SettingsAdminService
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @return array<string, mixed>
     */
    public function store(): array
    {
        return (array) $this->settings->get(SettingsService::STORE, []);
    }

    /**
     * @param  array<string, mixed>  $data  Validated StoreSettings
     * @return array<string, mixed>
     */
    public function updateStore(array $data): array
    {
        $this->settings->set(SettingsService::STORE, [
            'name_ar' => $data['name_ar'],
            'name_en' => $data['name_en'] ?? null,
            'logo_path' => $data['logo_path'] ?? null,
            'whatsapp' => $data['whatsapp'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address_ar' => $data['address_ar'] ?? null,
            'address_en' => $data['address_en'] ?? null,
            'map' => ['lat' => $data['map']['lat'] ?? null, 'lng' => $data['map']['lng'] ?? null],
            'email' => $data['email'] ?? null,
            'social' => (object) array_filter($data['social'] ?? [], fn (mixed $url) => filled($url)),
        ]);

        // TODO(T28): audit settings.store with before/after. TODO(T29): revalidate `settings`.
        return $this->store();
    }

    /**
     * @return array{cod: bool, shamcash: bool}
     */
    public function payments(): array
    {
        $methods = (array) $this->settings->get(SettingsService::PAYMENT_METHODS, []);

        return ['cod' => ($methods['cod'] ?? false) === true, 'shamcash' => ($methods['shamcash'] ?? false) === true];
    }

    /**
     * @param  array{cod: bool, shamcash: bool}  $data
     * @return array{cod: bool, shamcash: bool}
     */
    public function updatePayments(array $data): array
    {
        $methods = ['cod' => (bool) $data['cod'], 'shamcash' => (bool) $data['shamcash']];

        if (! $methods['cod'] && ! $methods['shamcash']) {
            throw ValidationException::withMessages(['cod' => __('content.payment_method_required')]);
        }

        $account = $this->shamcash();
        if ($methods['shamcash'] && (blank($account['account_number'] ?? null) || blank($account['account_name'] ?? null))) {
            throw ApiException::make('VALIDATION_FAILED', 422, ['shamcash' => 'not_configured']);
        }

        $this->settings->set(SettingsService::PAYMENT_METHODS, $methods);

        // TODO(T28): audit settings.payments with before/after. TODO(T29): revalidate `settings`.
        return $this->payments();
    }

    /**
     * @return array<string, mixed>
     */
    public function shamcash(): array
    {
        return (array) $this->settings->get(SettingsService::SHAMCASH, []);
    }

    /**
     * @param  array<string, mixed>  $data  Validated ShamcashSettings
     * @return array<string, mixed>
     */
    public function updateShamcash(array $data): array
    {
        $this->settings->set(SettingsService::SHAMCASH, [
            'account_number' => $data['account_number'],
            'account_name' => $data['account_name'],
            'qr_path' => $data['qr_path'] ?? null,
            'instructions_ar' => $data['instructions_ar'] ?? null,
            'instructions_en' => $data['instructions_en'] ?? null,
        ]);

        // TODO(T28): audit settings.shamcash with before/after. TODO(T29): revalidate `settings`.
        return $this->shamcash();
    }
}
