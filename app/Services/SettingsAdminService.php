<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The store's settings in the panel: store info, payment methods, the ShamCash account and the
 * announcement bar, kept by SettingsService. Each PUT replaces the whole group (fields not sent become
 * empty, or their default for the announcement bar). At least
 * one payment method stays on, and ShamCash can be turned on only once its account is saved.
 */
class SettingsAdminService
{
    public function __construct(private readonly ContentAdminService $content, private readonly SettingsService $settings, private readonly AuditLogger $audit, private readonly AnnouncementService $announcement) {}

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
        $this->save(SettingsService::STORE, 'settings.store_updated', [
            'name_ar' => $data['name_ar'],
            'name_en' => $data['name_en'] ?? null,
            'logo_path' => $data['logo_path'] ?? null,
            'whatsapp' => $data['whatsapp'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address_ar' => $data['address_ar'] ?? null,
            'address_en' => $data['address_en'] ?? null,
            'hours_ar' => $data['hours_ar'] ?? null,
            'hours_en' => $data['hours_en'] ?? null,
            'map_url' => $data['map_url'] ?? null,
            'map' => ['lat' => $data['map']['lat'] ?? null, 'lng' => $data['map']['lng'] ?? null],
            'email' => $data['email'] ?? null,
            'social' => (object) array_filter($data['social'] ?? [], fn (mixed $url) => filled($url)),
        ]);
        $this->content->showContactOnce();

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

        $this->save(SettingsService::PAYMENT_METHODS, 'settings.payments_updated', $methods);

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
        $this->save(SettingsService::SHAMCASH, 'settings.shamcash_updated', [
            'account_number' => $data['account_number'],
            'account_name' => $data['account_name'],
            'qr_path' => $data['qr_path'] ?? null,
            'instructions_ar' => $data['instructions_ar'] ?? null,
            'instructions_en' => $data['instructions_en'] ?? null,
        ]);

        return $this->shamcash();
    }

    /**
     * @return array<string, mixed>
     */
    public function announcement(): array
    {
        return $this->announcement->current();
    }

    /**
     * @param  array<string, mixed>  $data  Validated AnnouncementSettings
     * @return array<string, mixed>
     */
    public function updateAnnouncement(array $data): array
    {
        $this->save(SettingsService::ANNOUNCEMENT, 'settings.announcement_updated', $this->announcement->normalize($data));

        return $this->announcement();
    }

    /**
     * Replaces one settings group and audits the keys that changed (subject setting, no id).
     *
     * @param  array<string, mixed>  $value
     */
    private function save(string $key, string $action, array $value): void
    {
        DB::transaction(function () use ($key, $action, $value): void {
            [$before, $after] = $this->audit->diff((array) $this->settings->get($key, []), $value);
            $this->settings->set($key, $value);

            if ($after !== []) {
                $this->audit->log(AuditType::Settings, $action, 'setting', $before, $after);
            }
        });
    }
}
