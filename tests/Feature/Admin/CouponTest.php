<?php

use App\Enums\CouponUsageStatus;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\User;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
});

/**
 * A coupon with one active use.
 *
 * @param  array<string, mixed>  $attributes
 */
function usedCoupon(array $attributes = []): Coupon
{
    $coupon = Coupon::factory()->create(['uses_count' => 1, ...$attributes]);
    $order = Order::factory()->create(['discount_total' => '15.00']);
    CouponUsage::create(['coupon_id' => $coupon->id, 'user_id' => $order->user_id, 'order_id' => $order->id, 'status' => CouponUsageStatus::Active]);

    return $coupon;
}

it('creates a coupon with its code in upper case and dates in UTC', function () {
    $category = Category::factory()->create();

    $this->postJson('/api/v1/admin/coupons', [
        'code' => ' save10 ',
        'pct' => '12.50',
        'starts_at' => '2026-12-10T00:00:00+03:00',
        'ends_at' => null,
        'max_uses' => 100,
        'min_subtotal' => '50.00',
        'scope' => 'category',
        'category_id' => $category->id,
    ])->assertCreated()
        ->assertJsonPath('data.code', 'SAVE10')
        ->assertJsonPath('data.pct', '12.50')
        ->assertJsonPath('data.starts_at', '2026-12-09T21:00:00Z')
        ->assertJsonPath('data.min_subtotal', '50.00')
        ->assertJsonPath('data.category.id', $category->id)
        ->assertJsonPath('data.uses_count', 0);
});

it('treats save10 and SAVE10 as the same code', function () {
    Coupon::factory()->create(['code' => 'SAVE10']);

    $this->postJson('/api/v1/admin/coupons', ['code' => 'save10', 'pct' => '10'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code', 'details');
});

it('validates the input', function (array $input, string $field) {
    $this->postJson('/api/v1/admin/coupons', ['code' => 'NEW1', 'pct' => '10', ...$input])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field, 'details');
})->with([
    'pct below 1' => [['pct' => '0.5'], 'pct'],
    'pct above 90' => [['pct' => '91'], 'pct'],
    'code with spaces' => [['code' => 'SAVE 10'], 'code'],
    'code too short' => [['code' => 'AB'], 'code'],
    'category scope without a category' => [['scope' => 'category'], 'category_id'],
    'ends before it starts' => [['starts_at' => '2026-12-10T00:00:00Z', 'ends_at' => '2026-12-09T00:00:00Z'], 'ends_at'],
    'max_uses 0' => [['max_uses' => 0], 'max_uses'],
]);

it('lists coupons newest first, filtered by code and status', function () {
    Coupon::factory()->create(['code' => 'SUMMER', 'is_active' => false]);
    $this->travel(1)->second();
    Coupon::factory()->create(['code' => 'SUMMER2']);
    Coupon::factory()->create(['code' => 'WINTER']);

    $this->getJson('/api/v1/admin/coupons?q=summ')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.code', 'SUMMER2');
    $this->getJson('/api/v1/admin/coupons?is_active=0')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', 'SUMMER');
});

it('edits anything on an unused coupon', function () {
    $coupon = Coupon::factory()->create();

    $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['pct' => '20', 'code' => 'other'])
        ->assertOk()
        ->assertJsonPath('data.pct', '20.00')
        ->assertJsonPath('data.code', 'OTHER');
});

describe('a used coupon', function () {
    it('refuses a new pct but takes a new end date and the same pct', function () {
        $coupon = usedCoupon(['pct' => '10.00']);

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['pct' => '15'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pct', 'details');

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['pct' => '10', 'code' => strtolower($coupon->code), 'ends_at' => '2027-01-01T00:00:00Z', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.ends_at', '2027-01-01T00:00:00Z')
            ->assertJsonPath('data.is_active', false);
    });

    it('keeps max_uses at or above the uses so far', function () {
        $coupon = usedCoupon(['uses_count' => 3]);

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['max_uses' => 2])->assertUnprocessable()->assertJsonValidationErrors('max_uses', 'details');
        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['max_uses' => 3])->assertOk();
    });

    it('cannot be deleted', function () {
        $coupon = usedCoupon();

        $this->deleteJson("/api/v1/admin/coupons/{$coupon->id}")->assertStatus(409)->assertJsonPath('code', 'IN_USE');
        expect($coupon->fresh())->not->toBeNull();
    });

    it('lists its usages with the order', function () {
        $coupon = usedCoupon();
        $usage = $coupon->usages()->with('order')->first();

        $this->getJson("/api/v1/admin/coupons/{$coupon->id}/usages")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.order_number', $usage->order->number)
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.order_status', 'PENDING_CONFIRMATION')
            ->assertJsonPath('data.0.discount_total', '15.00');
    });
});

it('deletes an unused coupon', function () {
    $coupon = Coupon::factory()->create();

    $this->deleteJson("/api/v1/admin/coupons/{$coupon->id}")->assertNoContent();
    expect(Coupon::count())->toBe(0);
});

it('needs coupons.manage', function () {
    $this->withToken(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);

    $this->getJson('/api/v1/admin/coupons')->assertForbidden();
});

describe('types (REQ13)', function () {
    it('keeps only the fields of the type', function () {
        $id = $this->postJson('/api/v1/admin/coupons', ['code' => 'FIX5', 'type' => 'fixed', 'amount' => '5', 'pct' => '10', 'max_discount' => '3', 'applies_to' => 'all'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'fixed')->assertJsonPath('data.amount', '5.00')
            ->assertJsonPath('data.pct', null)->assertJsonPath('data.max_discount', null)
            ->assertJsonPath('data.applies_to', 'all')->assertJsonPath('data.discount_total', '0.00')
            ->json('data.id');

        $this->patchJson("/api/v1/admin/coupons/{$id}", ['type' => 'pct'])->assertUnprocessable()->assertJsonValidationErrors(['pct'], 'details');
        $this->patchJson("/api/v1/admin/coupons/{$id}", ['type' => 'pct', 'pct' => '20', 'max_discount' => '15'])
            ->assertOk()->assertJsonPath('data.amount', null)->assertJsonPath('data.max_discount', '15.00');
        $this->postJson('/api/v1/admin/coupons', ['code' => 'FIX6', 'type' => 'fixed'])->assertUnprocessable()->assertJsonValidationErrors(['amount'], 'details');
    });

    it('locks the new fields after use', function () {
        $coupon = usedCoupon(['max_discount' => '10.00']);

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['max_discount' => '20.00'])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['applies_to' => 'all'])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['type' => 'pct', 'max_discount' => '10', 'is_active' => false])->assertOk();
    });

    it('sums the discount of confirmed orders only', function () {
        $coupon = Coupon::factory()->create();
        foreach ([['DELIVERED', '4.50'], ['CONFIRMED', '2.00'], ['CANCELLED', '50.00'], ['PENDING_CONFIRMATION', '70.00']] as [$status, $discount]) {
            Order::factory()->create(['coupon_id' => $coupon->id, 'status' => $status, 'discount_total' => $discount]);
        }

        $this->getJson('/api/v1/admin/coupons')->assertJsonPath('data.0.discount_total', '6.50');
        $this->getJson("/api/v1/admin/coupons/{$coupon->id}")->assertJsonPath('data.discount_total', '6.50');
    });

    it('says whether a code is free', function () {
        $coupon = Coupon::factory()->create(['code' => 'RAMADAN10']);
        $check = fn (array $query) => $this->getJson(route('admin.coupons.code-available', $query))->assertOk()->json('data.available');

        expect($check(['code' => 'ramadan10']))->toBeFalse()
            ->and($check(['code' => 'ramadan10', 'except' => $coupon->id]))->toBeTrue()
            ->and($check(['code' => 'OTHER']))->toBeTrue();
    });
});
