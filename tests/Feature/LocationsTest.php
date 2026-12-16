<?php

use Smartlife\Locations\Database\Seeders\LocationsSeeder;
use Smartlife\Locations\Models\Country;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    // The Symfony test client sends "Accept-Language: en-us" by default; clear it so
    // requests behave like a client with no language preference (Arabic).
    $this->withHeader('Accept-Language', '');
});

describe('LocationsSeeder', function () {
    it('seeds Syria with 14 governorates', function () {
        $this->seed(LocationsSeeder::class);

        $syria = Country::firstWhere('code', 'SY');

        expect($syria)->not->toBeNull()
            ->and($syria->phone_code)->toBe('+963')
            ->and($syria->governorates()->count())->toBe(14)
            ->and($syria->governorates()->ordered()->first()->name_ar)->toBe('دمشق');
    });

    it('does not duplicate rows or reset admin changes when run again', function () {
        $this->seed(LocationsSeeder::class);
        $aleppo = Governorate::firstWhere('name_ar', 'حلب');
        $aleppo->update(['delivery_enabled' => false, 'sort' => 99]);

        $this->seed(LocationsSeeder::class);

        expect(Country::count())->toBe(1)
            ->and(Governorate::count())->toBe(14)
            ->and(District::count())->toBe(District::distinct()->count(['governorate_id', 'name_ar']))
            ->and($aleppo->fresh()->delivery_enabled)->toBeFalse()
            ->and($aleppo->fresh()->sort)->toBe(99);
    });
});

describe('GET /api/v1/locations/governorates', function () {
    it('returns only delivery-enabled governorates for delivery, ordered by sort', function () {
        $country = Country::factory()->create();
        $second = Governorate::factory()->for($country)->create(['sort' => 2]);
        $first = Governorate::factory()->for($country)->create(['sort' => 1]);
        Governorate::factory()->for($country)->deliveryDisabled()->create(['sort' => 0]);

        $this->getJson(route('locations.governorates.index', ['for' => 'delivery']))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id);
    });

    it('returns every governorate for signup', function () {
        $disabled = Governorate::factory()->deliveryDisabled()->create();

        $this->getJson(route('locations.governorates.index', ['for' => 'signup']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $disabled->id)
            ->assertJsonPath('data.0.delivery_enabled', false);
    });

    it('returns the contract shape with the Arabic name by default', function () {
        $governorate = Governorate::factory()->create([
            'name_ar' => 'دمشق',
            'name_en' => 'Damascus',
            'center_lat' => '33.5138000',
            'center_lng' => '36.2765000',
        ]);

        $this->getJson(route('locations.governorates.index', ['for' => 'signup']))
            ->assertOk()
            ->assertExactJson(['data' => [[
                'id' => $governorate->id,
                'name' => 'دمشق',
                'delivery_enabled' => true,
                'delivery_fee' => null,
                'delivery_days_min' => null,
                'delivery_days_max' => null,
                'center_lat' => 33.5138,
                'center_lng' => 36.2765,
            ]]]);
    });

    it('returns null coordinates when the center is not set', function () {
        Governorate::factory()->create(['center_lat' => null, 'center_lng' => null]);

        $this->getJson(route('locations.governorates.index', ['for' => 'signup']))
            ->assertJsonPath('data.0.center_lat', null)
            ->assertJsonPath('data.0.center_lng', null);
    });

    it('returns the English name with Accept-Language: en, falling back to Arabic', function () {
        Governorate::factory()->create(['sort' => 1, 'name_ar' => 'دمشق', 'name_en' => 'Damascus']);
        Governorate::factory()->create(['sort' => 2, 'name_ar' => 'حلب', 'name_en' => null]);

        $this->getJson(route('locations.governorates.index', ['for' => 'signup']), ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.name', 'Damascus')
            ->assertJsonPath('data.1.name', 'حلب');
    });

    it('rejects a missing or unknown "for" with VALIDATION_FAILED', function (?string $for) {
        $this->getJson(route('locations.governorates.index', array_filter(['for' => $for])))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['for'], 'details');
    })->with([
        'missing' => [null],
        'unknown' => ['checkout'],
    ]);
});

describe('GET /api/v1/locations/governorates/{id}/districts', function () {
    it('returns only visible districts of the governorate, ordered by sort', function () {
        $governorate = Governorate::factory()->create();
        $second = District::factory()->for($governorate)->create(['sort' => 2]);
        $first = District::factory()->for($governorate)->create(['sort' => 1, 'name_ar' => 'المزة', 'name_en' => 'Mezzeh']);
        District::factory()->for($governorate)->hidden()->create(['sort' => 0]);
        District::factory()->create();

        $this->getJson(route('locations.governorates.districts.index', $governorate))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0', ['id' => $first->id, 'name' => 'المزة'])
            ->assertJsonPath('data.1.id', $second->id);
    });

    it('returns the English district name with Accept-Language: en', function () {
        $district = District::factory()->create(['name_ar' => 'المزة', 'name_en' => 'Mezzeh']);

        $this->getJson(route('locations.governorates.districts.index', $district->governorate_id), ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.name', 'Mezzeh');
    });

    it('returns NOT_FOUND for an unknown governorate', function () {
        $this->getJson(route('locations.governorates.districts.index', 999999))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});
