<?php

use App\Models\Address;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\TraderProfile;
use App\Models\User;
use App\Models\Variant;
use App\Services\DistrictMatcher;
use App\Services\SettingsService;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->damascus = Governorate::factory()->create(['name_ar' => 'دمشق', 'name_en' => 'Damascus', 'sort' => 1]);
    $this->rif = Governorate::factory()->create(['name_ar' => 'ريف دمشق', 'name_en' => 'Rif Dimashq', 'sort' => 2]);
});

function locationsPanel(): User
{
    app('auth')->forgetGuards();
    $staff = User::query()->where('type', 'staff')->first() ?? User::factory()->staff()->create();
    test()->withToken($staff->createToken('admin', ['admin'])->plainTextToken);

    return $staff;
}

function customOrder(Governorate $governorate, string $text): Order
{
    return Order::factory()->create(['governorate_id' => $governorate->id, 'district_name' => $text, 'district_other' => true]);
}

describe('governorates', function () {
    it('lists every governorate in order with its district count', function () {
        locationsPanel();
        District::factory()->count(2)->create(['governorate_id' => $this->rif->id]);
        $this->damascus->update(['sort' => 5]);

        $this->getJson(route('admin.governorates.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->rif->id)
            ->assertJsonPath('data.0.districts_count', 2)
            ->assertJsonPath('data.0.name_en', 'Rif Dimashq')
            ->assertJsonPath('data.1.id', $this->damascus->id);
    });

    it('turns delivery off: hidden for delivery, kept for signup, and refused at checkout', function () {
        locationsPanel();

        $this->patchJson(route('admin.governorates.update', $this->damascus), ['delivery_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.delivery_enabled', false);

        $delivery = collect($this->getJson('/api/v1/locations/governorates?for=delivery')->json('data'))->pluck('id');
        $signup = collect($this->getJson('/api/v1/locations/governorates?for=signup')->json('data'))->pluck('id');
        expect($delivery)->not->toContain($this->damascus->id)
            ->and($signup)->toContain($this->damascus->id);

        app(SettingsService::class)->set(SettingsService::PAYMENT_METHODS, ['cod' => true, 'shamcash' => false]);
        $customer = User::factory()->customer()->create();
        $variant = Variant::factory()->for(Product::factory()->create(['is_visible' => true, 'is_publishable' => true]))
            ->create(['retail_price' => '100.00', 'wholesale_price' => null, 'combination_key' => 'default']);
        Cart::create(['user_id' => $customer->id])->items()->create(['variant_id' => $variant->id, 'qty' => 1]);

        app('auth')->forgetGuards();
        $this->withToken($customer->createToken('store', ['store'])->plainTextToken)
            ->postJson('/api/v1/checkout/quote', ['governorate_id' => $this->damascus->id, 'payment_method' => 'cod'])
            ->assertConflict()
            ->assertJsonPath('code', 'GOVERNORATE_DISABLED');
    });

    it('renames and reorders', function () {
        locationsPanel();

        $this->patchJson(route('admin.governorates.update', $this->damascus), ['name_ar' => 'مدينة دمشق', 'name_en' => null, 'sort' => 9])
            ->assertOk()
            ->assertJsonPath('data.name_ar', 'مدينة دمشق')
            ->assertJsonPath('data.name_en', null)
            ->assertJsonPath('data.sort', 9);
    });

    it('cannot be created or deleted', function () {
        locationsPanel();

        $this->postJson('/api/v1/admin/governorates', ['name_ar' => 'جديدة'])->assertMethodNotAllowed();
        $this->deleteJson('/api/v1/admin/governorates/'.$this->damascus->id)->assertMethodNotAllowed();
    });
});

describe('districts', function () {
    it('lists visible and hidden districts of one governorate in order', function () {
        locationsPanel();
        $second = District::factory()->create(['governorate_id' => $this->damascus->id, 'sort' => 2, 'is_visible' => false]);
        $first = District::factory()->create(['governorate_id' => $this->damascus->id, 'sort' => 1]);
        District::factory()->create(['governorate_id' => $this->rif->id]);

        $this->getJson(route('admin.districts.index', ['governorate_id' => $this->damascus->id]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.1.is_visible', false);

        $this->getJson(route('admin.districts.index'))->assertUnprocessable()->assertJsonValidationErrors(['governorate_id'], 'details');
    });

    it('creates a district at the end of its governorate', function () {
        locationsPanel();
        District::factory()->create(['governorate_id' => $this->damascus->id, 'sort' => 4]);

        $this->postJson(route('admin.districts.store'), ['governorate_id' => $this->damascus->id, 'name_ar' => 'باب توما', 'name_en' => 'Bab Touma'])
            ->assertCreated()
            ->assertJsonPath('data.name_ar', 'باب توما')
            ->assertJsonPath('data.is_visible', true)
            ->assertJsonPath('data.sort', 5);
    });

    it('refuses a name already used in the same governorate only', function () {
        locationsPanel();
        District::factory()->create(['governorate_id' => $this->damascus->id, 'name_ar' => 'المزة']);

        $this->postJson(route('admin.districts.store'), ['governorate_id' => $this->damascus->id, 'name_ar' => 'المزة'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name_ar'], 'details');

        $this->postJson(route('admin.districts.store'), ['governorate_id' => $this->rif->id, 'name_ar' => 'المزة'])->assertCreated();
    });

    it('requires the governorate and the name on create', function () {
        locationsPanel();

        $this->postJson(route('admin.districts.store'), ['name_ar' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['governorate_id', 'name_ar'], 'details');
    });

    it('hides a district from the public list while an old address keeps its name', function () {
        locationsPanel();
        $district = District::factory()->create(['governorate_id' => $this->damascus->id, 'name_ar' => 'القصاع']);
        $customer = User::factory()->customer()->create();
        Address::factory()->for($customer)->create(['governorate_id' => $this->damascus->id, 'district_id' => $district->id, 'district_other' => null]);

        $this->patchJson(route('admin.districts.update', $district), ['is_visible' => false])
            ->assertOk()
            ->assertJsonPath('data.is_visible', false);

        expect($this->getJson("/api/v1/locations/governorates/{$this->damascus->id}/districts")->json('data'))->toBe([]);

        app('auth')->forgetGuards();
        $this->withToken($customer->createToken('store', ['store'])->plainTextToken)
            ->getJson(route('store.me.addresses.index'))
            ->assertJsonPath('data.0.district.name', 'القصاع');
    });

    it('moves an unused district to another governorate', function () {
        locationsPanel();
        $district = District::factory()->create(['governorate_id' => $this->damascus->id, 'name_ar' => 'جرمانا']);

        $this->patchJson(route('admin.districts.update', $district), ['governorate_id' => $this->rif->id])
            ->assertOk()
            ->assertJsonPath('data.governorate_id', $this->rif->id)
            ->assertJsonPath('data.name_ar', 'جرمانا');
    });

    it('refuses to delete or move a used district, with the counts', function (string $usedBy, array $counts) {
        locationsPanel();
        $district = District::factory()->create(['governorate_id' => $this->damascus->id]);
        $place = ['governorate_id' => $district->governorate_id, 'district_id' => $district->id];
        match ($usedBy) {
            'order' => Order::factory()->count(2)->create($place),
            'address' => Address::factory()->create([...$place, 'district_other' => null]),
            'trader' => TraderProfile::factory()->create([...$place, 'district_other' => null]),
        };

        $this->deleteJson(route('admin.districts.destroy', $district))
            ->assertConflict()
            ->assertJsonPath('code', 'IN_USE')
            ->assertJsonPath('details', $counts);

        $this->patchJson(route('admin.districts.update', $district), ['governorate_id' => $this->rif->id])
            ->assertConflict()
            ->assertJsonPath('code', 'IN_USE');

        expect($district->fresh()->governorate_id)->toBe($this->damascus->id);
    })->with([
        'an order' => ['order', ['orders_count' => 2, 'addresses_count' => 0, 'traders_count' => 0]],
        'an address' => ['address', ['orders_count' => 0, 'addresses_count' => 1, 'traders_count' => 0]],
        'a trader profile' => ['trader', ['orders_count' => 0, 'addresses_count' => 0, 'traders_count' => 1]],
    ]);

    it('deletes an unused district', function () {
        locationsPanel();
        $district = District::factory()->create(['governorate_id' => $this->damascus->id]);

        $this->deleteJson(route('admin.districts.destroy', $district))->assertNoContent();
        expect(District::find($district->id))->toBeNull();
    });

    it('sorts every district of one governorate', function () {
        locationsPanel();
        [$a, $b] = District::factory()->count(2)->create(['governorate_id' => $this->damascus->id]);
        $other = District::factory()->create(['governorate_id' => $this->rif->id]);

        $this->putJson(route('admin.districts.sort'), ['ids' => [$b->id, $a->id]])->assertNoContent();
        expect($b->fresh()->sort)->toBe(0)->and($a->fresh()->sort)->toBe(1);

        $this->putJson(route('admin.districts.sort'), ['ids' => [$b->id]])->assertUnprocessable()->assertJsonValidationErrors(['ids'], 'details');
        $this->putJson(route('admin.districts.sort'), ['ids' => [$b->id, $a->id, $other->id]])->assertUnprocessable();
        $this->putJson(route('admin.districts.sort'), ['ids' => [999999]])->assertUnprocessable();
    });
});

describe('custom districts', function () {
    it('groups the texts customers typed, most used first', function () {
        locationsPanel();
        customOrder($this->damascus, '  باب توما');
        customOrder($this->damascus, 'باب  توما ');
        customOrder($this->damascus, 'باب توما');
        customOrder($this->damascus, 'Old City');
        customOrder($this->damascus, 'old city');
        customOrder($this->rif, 'باب توما');
        Order::factory()->create(['governorate_id' => $this->damascus->id, 'district_name' => 'المزة', 'district_other' => false]);

        $this->getJson(route('admin.districts.custom'))
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0', ['governorate_id' => $this->damascus->id, 'governorate_name' => 'دمشق', 'text' => 'باب توما', 'count' => 3])
            ->assertJsonPath('data.1.count', 2)
            ->assertJsonPath('data.2.governorate_id', $this->rif->id);

        $this->getJson(route('admin.districts.custom', ['governorate_id' => $this->rif->id]))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.count', 1);
    });

    it('leaves out a text once it is an official district of that governorate', function () {
        locationsPanel();
        customOrder($this->damascus, ' باب توما');
        customOrder($this->rif, 'باب توما');

        $this->postJson(route('admin.districts.store'), ['governorate_id' => $this->damascus->id, 'name_ar' => 'باب توما'])->assertCreated();

        $this->getJson(route('admin.districts.custom'))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.governorate_id', $this->rif->id);
    });
});

it('refuses a store token', function () {
    $this->withToken(User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken)
        ->getJson(route('admin.governorates.index'))
        ->assertForbidden();
});

describe('REQ13', function () {
    it('sets the delivery fee and time, checking the days against the saved ones', function () {
        locationsPanel();
        $update = fn (array $data) => $this->patchJson(route('admin.governorates.update', $this->damascus), $data);

        $update(['delivery_fee' => '2.5', 'delivery_days_min' => 1, 'delivery_days_max' => 2])
            ->assertOk()->assertJsonPath('data.delivery_fee', '2.50')->assertJsonPath('data.delivery_days_max', 2);
        $update(['delivery_days_min' => 3])->assertUnprocessable()->assertJsonValidationErrors(['delivery_days_max'], 'details');
        $update(['delivery_fee' => '-1'])->assertUnprocessable();
        $this->getJson('/api/v1/locations/governorates?for=delivery')->assertJsonFragment(['id' => $this->damascus->id, 'delivery_fee' => '2.50', 'delivery_days_min' => 1]);
        $update(['delivery_fee' => null])->assertOk()->assertJsonPath('data.delivery_fee', null);
    });

    it('groups the spellings of one name', function () {
        locationsPanel();
        foreach (['الشعلة', 'الشعلة', 'شعله', ' الشعله '] as $text) {
            customOrder($this->damascus, $text);
        }

        $this->getJson(route('admin.districts.custom'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.text', 'الشعلة')->assertJsonPath('data.0.count', 4);
    });

    it('merges a typed text into a district and links the next orders by its alias', function () {
        locationsPanel();
        $district = District::factory()->create(['governorate_id' => $this->damascus->id, 'name_ar' => 'باب توما']);
        $order = customOrder($this->damascus, 'القصاع');
        $elsewhere = customOrder($this->rif, 'القصاع');

        $this->postJson(route('admin.districts.merge', $district), ['text' => 'قصاع'])
            ->assertOk()->assertJsonPath('data.linked_orders', 1)->assertJsonPath('data.district.id', $district->id);

        expect($order->fresh())->district_id->toBe($district->id)->district_other->toBeFalse()->district_name->toBe('القصاع')
            ->and($elsewhere->fresh()->district_id)->toBeNull()
            ->and(app(DistrictMatcher::class)->match($this->damascus->id, 'القصّاع')?->id)->toBe($district->id)
            ->and(app(DistrictMatcher::class)->match($this->rif->id, 'القصاع'))->toBeNull();
    });

    it('links the orders of a district added from a typed text', function () {
        locationsPanel();
        $order = customOrder($this->damascus, 'الميدن');

        $id = $this->postJson(route('admin.districts.store'), ['governorate_id' => $this->damascus->id, 'name_ar' => 'الميدان', 'from_text' => 'الميدن'])->assertCreated()->json('data.id');

        expect($order->fresh()->district_id)->toBe($id);
        $this->getJson(route('admin.districts.custom'))->assertJsonCount(0, 'data');
    });

    it('ignores a text and brings it back', function () {
        locationsPanel();
        customOrder($this->damascus, 'قرب الجامع');
        $body = ['governorate_id' => $this->damascus->id, 'text' => 'قرب الجامع'];

        $this->postJson(route('admin.districts.custom.ignore'), $body)->assertNoContent();
        $this->getJson(route('admin.districts.custom'))->assertJsonCount(0, 'data');
        $this->getJson(route('admin.districts.custom', ['ignored' => 1]))->assertJsonCount(1, 'data');

        $this->deleteJson(route('admin.districts.custom.restore'), $body)->assertNoContent();
        $this->getJson(route('admin.districts.custom'))->assertJsonCount(1, 'data');
        $this->postJson(route('admin.districts.custom.ignore'), ['governorate_id' => $this->damascus->id, 'text' => ' - '])->assertUnprocessable();
    });
});
