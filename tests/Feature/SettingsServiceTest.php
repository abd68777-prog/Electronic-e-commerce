<?php

use App\Enums\PaymentMethod;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->settings = app(SettingsService::class);
});

it('returns the default for a missing key', function () {
    expect($this->settings->get('store.missing'))->toBeNull()
        ->and($this->settings->get('store.missing', ['a' => 1]))->toBe(['a' => 1]);
});

it('sets a value and reads it back', function () {
    $this->settings->set('store.info', ['name_ar' => 'متجر']);

    expect($this->settings->get('store.info'))->toBe(['name_ar' => 'متجر'])
        ->and(Setting::find('store.info')->value)->toBe(['name_ar' => 'متجر']);
});

it('reads from the cache until set() clears it', function () {
    $this->settings->set('payments.methods', ['cod' => true, 'shamcash' => true]);
    $this->settings->get('payments.methods');

    DB::table('settings')->where('key', 'payments.methods')->update(['value' => json_encode(['cod' => false, 'shamcash' => false])]);

    expect($this->settings->get('payments.methods'))->toBe(['cod' => true, 'shamcash' => true])
        ->and(Cache::has('settings:payments.methods'))->toBeTrue();

    $this->settings->set('payments.methods', ['cod' => true, 'shamcash' => false]);

    expect($this->settings->get('payments.methods'))->toBe(['cod' => true, 'shamcash' => false])
        ->and($this->settings->enabledPaymentMethods())->toBe([PaymentMethod::Cod]);
});

it('caches a missing key, and set() replaces it', function () {
    expect($this->settings->get('store.info', 'default'))->toBe('default');

    $this->settings->set('store.info', ['name_ar' => 'متجر']);

    expect($this->settings->get('store.info', 'default'))->toBe(['name_ar' => 'متجر']);
});

it('returns a group by key prefix', function () {
    $this->settings->set('payments.methods', ['cod' => true]);
    $this->settings->set('payments.shamcash', ['account_number' => '123']);
    $this->settings->set('paymentsx.other', ['x' => 1]);
    $this->settings->set('store.info', ['name_ar' => 'متجر']);

    expect($this->settings->group('payments'))->toBe([
        'payments.methods' => ['cod' => true],
        'payments.shamcash' => ['account_number' => '123'],
    ]);
});
