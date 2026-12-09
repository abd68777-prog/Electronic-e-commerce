<?php

use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    Storage::fake('public');
    $this->settings = app(SettingsService::class);
    $this->settings->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);
    $this->settings->set(SettingsService::SHAMCASH, ['account_number' => '', 'account_name' => '', 'qr_path' => null]);
});

function settingsPanel(string $type = 'owner'): User
{
    app('auth')->forgetGuards();
    $admin = User::query()->where('type', $type)->first() ?? User::factory()->{$type}()->create();
    test()->withToken($admin->createToken('admin', ['admin'])->plainTextToken);

    return $admin;
}

function settingsUpload(string $purpose): string
{
    $path = "uploads/{$purpose}/".fake()->uuid().'.webp';
    Storage::disk('public')->put($path, 'webp');

    return $path;
}

describe('store', function () {
    it('saves the store info and the store shows the new name at once', function () {
        settingsPanel();
        $logo = settingsUpload('store_logo');

        $this->putJson(route('admin.settings.store.update'), [
            'name_ar' => 'سمارت لايف', 'name_en' => 'Smart Life', 'logo_path' => $logo, 'whatsapp' => '963944123456',
            'map' => ['lat' => 33.51, 'lng' => 36.29], 'email' => 'hello@example.com',
            'social' => ['instagram' => 'https://instagram.com/smartlife'],
        ])
            ->assertOk()
            ->assertJsonPath('data.name_ar', 'سمارت لايف')
            ->assertJsonPath('data.logo_url', Storage::disk('public')->url($logo))
            ->assertJsonPath('data.map', ['lat' => 33.51, 'lng' => 36.29])
            ->assertJsonPath('data.social.instagram', 'https://instagram.com/smartlife')
            ->assertJsonPath('data.phone', null);

        app('auth')->forgetGuards();
        $this->withToken('')->getJson('/api/v1/settings/public')
            ->assertJsonPath('data.store.name', 'سمارت لايف')
            ->assertJsonPath('data.store.whatsapp', '963944123456');

        settingsPanel();
        $this->getJson(route('admin.settings.store'))->assertJsonPath('data.email', 'hello@example.com');
    });

    it('refuses invalid fields', function (array $input, string $field) {
        settingsPanel();

        $this->putJson(route('admin.settings.store.update'), ['name_ar' => 'متجر', ...$input])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field], 'details');
    })->with([
        'whatsapp with +' => [['whatsapp' => '+963944123456'], 'whatsapp'],
        'an http social link' => [['social' => ['facebook' => 'http://facebook.com/x']], 'social.facebook'],
        'an unknown network' => [['social' => ['myspace' => 'https://myspace.com/x']], 'social'],
        'a logo never uploaded' => [['logo_path' => 'uploads/store_logo/missing.webp'], 'logo_path'],
        'a bad email' => [['email' => 'not-an-email'], 'email'],
        'half a map point' => [['map' => ['lat' => 33.5]], 'map.lng'],
        'no name' => [['name_ar' => ''], 'name_ar'],
    ]);
});

describe('payments', function () {
    it('refuses turning both methods off', function () {
        settingsPanel();

        $this->putJson(route('admin.settings.payments.update'), ['cod' => false, 'shamcash' => false])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED');
    });

    it('turns ShamCash on only once its account is saved', function () {
        settingsPanel();

        $this->putJson(route('admin.settings.payments.update'), ['cod' => true, 'shamcash' => true])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('details.shamcash', 'not_configured');

        $this->putJson(route('admin.settings.shamcash.update'), ['account_number' => '5550001112', 'account_name' => 'Smart Life LLC'])->assertOk();

        $this->putJson(route('admin.settings.payments.update'), ['cod' => false, 'shamcash' => true])
            ->assertOk()
            ->assertJsonPath('data', ['cod' => false, 'shamcash' => true]);

        app('auth')->forgetGuards();
        $this->withToken('')->getJson('/api/v1/settings/public')->assertJsonPath('data.payment_methods', ['shamcash']);
    });
});

describe('shamcash', function () {
    it('saves the account with a QR link', function () {
        settingsPanel();
        $qr = settingsUpload('shamcash_qr');

        $this->putJson(route('admin.settings.shamcash.update'), [
            'account_number' => '5550001112', 'account_name' => 'Smart Life LLC', 'qr_path' => $qr, 'instructions_ar' => 'حوّل ثم ارفع الإيصال',
        ])
            ->assertOk()
            ->assertJsonPath('data.qr_url', Storage::disk('public')->url($qr))
            ->assertJsonPath('data.instructions_en', null);

        $this->getJson(route('admin.settings.shamcash'))->assertJsonPath('data.account_name', 'Smart Life LLC');
    });

    it('refuses invalid fields', function (array $input, string $field) {
        settingsPanel();

        $this->putJson(route('admin.settings.shamcash.update'), ['account_number' => '5550001112', 'account_name' => 'Smart Life', ...$input])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field], 'details');
    })->with([
        'a short number' => [['account_number' => '123'], 'account_number'],
        'a one-letter name' => [['account_name' => 'S'], 'account_name'],
        'HTML in the instructions' => [['instructions_ar' => '<b>حوّل</b>'], 'instructions_ar'],
        'a QR of another purpose' => [fn () => ['qr_path' => settingsUpload('banner')], 'qr_path'],
    ]);
});

it('keeps staff out of the settings but lets them manage content', function () {
    settingsPanel('staff');

    foreach (['admin.settings.store', 'admin.settings.payments', 'admin.settings.shamcash'] as $route) {
        $this->getJson(route($route))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    }
    $this->putJson(route('admin.settings.payments.update'), ['cod' => true, 'shamcash' => false])->assertForbidden();

    $this->getJson(route('admin.banners.index'))->assertOk();
    $this->getJson(route('admin.pages.index'))->assertOk();
});
