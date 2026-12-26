<?php

use App\Enums\TraderStatus;
use App\Enums\VariantStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ExchangeRate;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

/**
 * A visible, publishable product and its variant (wholesale 777.77 unless given).
 *
 * @param  array<string, mixed>  $variant
 * @param  array<string, mixed>  $product
 */
function cartVariant(array $variant = [], array $product = []): Variant
{
    $product = $product['_model'] ?? Product::factory()->create(['is_visible' => true, 'is_publishable' => true, 'is_available' => true, ...$product]);
    ProductImage::factory()->for($product)->create();

    return Variant::factory()->for($product)->create(['retail_price' => '900.00', 'wholesale_price' => '777.77', ...$variant]);
}

function cartAs(User $user): void
{
    test()->withToken($user->createToken('store', ['store'])->plainTextToken);
}

function addToCart(Variant $variant, int $qty = 1): TestResponse
{
    return test()->postJson('/api/v1/cart/items', ['variant_id' => $variant->id, 'qty' => $qty]);
}

describe('guest preview', function () {
    it('prices the lines at retail and writes nothing', function () {
        $ok = cartVariant(['compare_at_price' => '1000.00']);
        $off = cartVariant(['is_available' => false]);
        $archived = cartVariant(['status' => VariantStatus::Archived]);

        $data = $this->postJson('/api/v1/cart/preview', ['items' => [
            ['variant_id' => $ok->id, 'qty' => 2],
            ['variant_id' => $off->id, 'qty' => 1],
            ['variant_id' => $archived->id, 'qty' => 1],
            ['variant_id' => 999999, 'qty' => 1],
            ['variant_id' => $ok->id, 'qty' => 1],
        ]])->assertOk()->json('data');

        expect($data['lines'])->toHaveCount(3)
            ->and($data['lines'][0])->toMatchArray([
                'id' => null, 'variant_id' => $ok->id, 'qty' => 3, 'status' => 'ok',
                'unit_price' => '900.00', 'price_type' => 'retail', 'line_total' => '2700.00',
                'compare_at_price' => '1000.00', 'variant_label' => null,
            ])
            ->and($data['lines'][0]['product']['slug'])->toBe($ok->product->slug)
            ->and($data['lines'][1])->toMatchArray(['status' => 'unavailable', 'unit_price' => null])
            ->and($data['lines'][2]['status'])->toBe('removed')
            ->and($data)->toMatchArray(['subtotal' => '2700.00', 'item_count' => 5, 'has_blocking_lines' => true])
            ->and(Cart::count())->toBe(0)
            ->and(CartItem::count())->toBe(0);
    });

    it('rejects more than 200 items or a quantity above 999', function (array $items) {
        $this->postJson('/api/v1/cart/preview', ['items' => $items])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');
    })->with([
        '201 items' => [array_fill(0, 201, ['variant_id' => 1, 'qty' => 1])],
        'qty 1000' => [[['variant_id' => 1, 'qty' => 1000]]],
    ]);
});

describe('account cart', function () {
    beforeEach(function () {
        $this->user = User::factory()->customer()->create();
        cartAs($this->user);
    });

    it('needs a store token', function () {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/cart')->assertUnauthorized();
    });

    it('is empty before anything is added', function () {
        $this->getJson('/api/v1/cart')->assertOk()->assertExactJson(['data' => [
            'lines' => [], 'subtotal' => '0.00', 'subtotal_syp' => null, 'item_count' => 0, 'has_blocking_lines' => false,
        ]]);
    });

    it('adds up the quantity of the same variant, 999 at most', function () {
        $variant = cartVariant();

        addToCart($variant, 2)->assertOk();
        addToCart($variant, 3)->assertOk()->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.qty', 5);
        addToCart($variant, 998)->assertJsonPath('data.lines.0.qty', 999);
    });

    it('lists the newest line first, labelled by option position', function () {
        $color = OptionType::factory()->create();
        $storage = OptionType::factory()->create();
        $black = OptionValue::factory()->for($color)->create(['name_ar' => 'أسود']);
        $gb = OptionValue::factory()->for($storage)->create(['name_ar' => '128GB']);

        $first = cartVariant();
        $second = cartVariant();
        $second->product->optionTypes()->attach([$storage->id => ['position' => 2], $color->id => ['position' => 1]]);
        $second->values()->attach([$gb->id, $black->id]);

        addToCart($first);
        $this->travel(1)->second();
        addToCart($second)
            ->assertJsonPath('data.lines.0.variant_id', $second->id)
            ->assertJsonPath('data.lines.0.variant_label', 'أسود / 128GB')
            ->assertJsonPath('data.lines.1.variant_id', $first->id);
    });

    it('refuses a variant that is archived, hidden or unavailable', function (Closure $make) {
        $variant = $make();

        addToCart($variant)->assertStatus(409)
            ->assertJsonPath('code', 'ITEM_UNAVAILABLE')
            ->assertJsonPath('details.lines.0.variant_id', $variant->id);
        expect(CartItem::count())->toBe(0);
    })->with([
        'archived' => [fn () => cartVariant(['status' => VariantStatus::Archived])],
        'hidden product' => [fn () => cartVariant([], ['is_visible' => false])],
        'unavailable' => [fn () => cartVariant(['is_available' => false])],
    ]);

    it('refuses a variant that does not exist and a 51st line', function () {
        $this->postJson('/api/v1/cart/items', ['variant_id' => 999999, 'qty' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('variant_id', 'details');

        $product = Product::factory()->create(['is_visible' => true, 'is_publishable' => true]);
        $cart = Cart::create(['user_id' => $this->user->id]);
        foreach (range(1, 50) as $i) {
            $cart->items()->create(['variant_id' => Variant::factory()->for($product)->create(['combination_key' => "k{$i}"])->id, 'qty' => 1]);
        }

        addToCart(cartVariant())->assertUnprocessable()->assertJsonValidationErrors('variant_id', 'details');
        addToCart(Variant::find($cart->items()->first()->variant_id))->assertOk();
    });

    it('shows a changed price once, then ok', function (?string $rate, ?string $previousSyp) {
        if ($rate !== null) {
            ExchangeRate::query()->create(['rate' => $rate, 'checked_at' => now()]);
        }

        $variant = cartVariant();
        addToCart($variant)->assertJsonPath('data.lines.0.status', 'ok');

        $variant->update(['retail_price' => '950.00']);

        $this->getJson('/api/v1/cart')
            ->assertJsonPath('data.lines.0.status', 'price_changed')
            ->assertJsonPath('data.lines.0.unit_price', '950.00')
            ->assertJsonPath('data.lines.0.previous_unit_price', '900.00')
            ->assertJsonPath('data.lines.0.previous_unit_price_syp', $previousSyp)
            ->assertJsonPath('data.subtotal', '950.00')
            ->assertJsonPath('data.has_blocking_lines', false);

        $this->getJson('/api/v1/cart')
            ->assertJsonPath('data.lines.0.status', 'ok')
            ->assertJsonPath('data.lines.0.previous_unit_price', null)
            ->assertJsonPath('data.lines.0.previous_unit_price_syp', null);
    })->with([[null, null], ['155.00', '139500']]);

    it('marks an archived variant removed, and clears it with DELETE /cart/unavailable', function () {
        $kept = cartVariant();
        $archived = cartVariant();
        addToCart($kept);
        addToCart($archived);

        $archived->update(['status' => VariantStatus::Archived]);

        $this->getJson('/api/v1/cart')
            ->assertJsonPath('data.has_blocking_lines', true)
            ->assertJsonPath('data.lines.0.status', 'removed')
            ->assertJsonPath('data.subtotal', '900.00');

        $this->deleteJson('/api/v1/cart/unavailable')
            ->assertOk()
            ->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.variant_id', $kept->id)
            ->assertJsonPath('data.has_blocking_lines', false);
    });

    it('changes and deletes a line', function () {
        $id = addToCart(cartVariant())->json('data.lines.0.id');

        $this->patchJson("/api/v1/cart/items/{$id}", ['qty' => 7])->assertOk()->assertJsonPath('data.lines.0.qty', 7);
        $this->patchJson("/api/v1/cart/items/{$id}", ['qty' => 0])->assertUnprocessable();
        $this->deleteJson("/api/v1/cart/items/{$id}")->assertOk()->assertJsonCount(0, 'data.lines');
    });

    it('returns 404 for a line of another user', function () {
        $other = User::factory()->customer()->create();
        $cart = Cart::create(['user_id' => $other->id]);
        $item = $cart->items()->create(['variant_id' => cartVariant()->id, 'qty' => 1]);

        $this->patchJson("/api/v1/cart/items/{$item->id}", ['qty' => 5])->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->deleteJson("/api/v1/cart/items/{$item->id}")->assertNotFound();
        expect($item->fresh()->qty)->toBe(1);
    });

    it('merges the browser cart keeping the larger quantity, ignoring invalid items', function () {
        $both = cartVariant();
        $smaller = cartVariant();
        $new = cartVariant();
        $archived = cartVariant(['status' => VariantStatus::Archived]);
        addToCart($both, 3);
        addToCart($smaller, 5);

        $data = $this->postJson('/api/v1/cart/merge', ['items' => [
            ['variant_id' => $both->id, 'qty' => 4],
            ['variant_id' => $smaller->id, 'qty' => 2],
            ['variant_id' => $new->id, 'qty' => 1],
            ['variant_id' => $archived->id, 'qty' => 1],
            ['variant_id' => 999999, 'qty' => 1],
        ]])->assertOk()->json('data');

        expect(collect($data['lines'])->pluck('qty', 'variant_id')->all())->toEqualCanonicalizing([$both->id => 4, $smaller->id => 5, $new->id => 1])
            ->and(CartItem::count())->toBe(3);
    });
});

describe('wholesale', function () {
    beforeEach(function () {
        $this->product = Product::factory()->create(['is_visible' => true, 'is_publishable' => true, 'wholesale_min_qty' => 10]);
        $this->black = cartVariant(['combination_key' => 'black'], ['_model' => $this->product]);
        $this->white = cartVariant(['combination_key' => 'white'], ['_model' => $this->product]);
    });

    it('hints an approved trader below the minimum, then prices both colours wholesale', function () {
        cartAs(User::factory()->trader()->create());

        addToCart($this->black, 4);
        addToCart($this->white, 4)
            ->assertJsonPath('data.lines.0.price_type', 'retail')
            ->assertJsonPath('data.lines.0.wholesale_hint', ['qty_needed' => 2, 'wholesale_unit_price' => '777.77', 'wholesale_unit_price_syp' => null])
            ->assertJsonPath('data.lines.1.wholesale_hint.qty_needed', 2);

        $data = addToCart($this->black, 2)->json('data');

        expect(collect($data['lines'])->pluck('price_type')->all())->toBe(['wholesale', 'wholesale'])
            ->and(collect($data['lines'])->pluck('status')->all())->toBe(['ok', 'ok'])
            ->and($data['lines'][0])->not->toHaveKey('wholesale_hint')
            ->and($data['subtotal'])->toBe('7777.70');
    });

    it('never reaches a retail customer, a pending trader or a guest', function (?Closure $viewer) {
        if ($viewer === null) {
            $content = $this->postJson('/api/v1/cart/preview', ['items' => [['variant_id' => $this->black->id, 'qty' => 4]]])->getContent();
        } else {
            cartAs($viewer());
            $content = addToCart($this->black, 4)->getContent();
        }

        expect($content)->toContain('900.00')->not->toContain('777.77')->not->toContain('wholesale_hint');
    })->with([
        'a guest' => [null],
        'a retail customer' => [fn () => User::factory()->customer()->create()],
        'a pending trader' => [fn () => User::factory()->trader(TraderStatus::Pending)->create()],
    ]);
});
