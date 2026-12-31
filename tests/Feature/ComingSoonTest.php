<?php

use App\Enums\OrderStatus;
use App\Jobs\RevalidateStorefront;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->withToken(User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken);
});

/**
 * A product in the store whose only variant ran out.
 *
 * @param  array<string, mixed>  $attributes
 */
function soldOutProduct(array $attributes = []): Product
{
    $product = Product::factory()->published()->create(['is_available' => false, ...$attributes]);
    $product->variants()->update(['is_available' => false, 'stock_qty' => 0]);

    return $product;
}

it('marks a product that ran out as coming soon, audited, and says so in the store', function () {
    $product = soldOutProduct();

    $this->patchJson(route('admin.products.update', $product), ['coming_soon' => true])
        ->assertOk()
        ->assertJsonPath('data.coming_soon', true)
        ->assertJsonPath('data.is_available', false);

    $this->getJson(route('admin.products.index'))->assertOk()->assertJsonPath('data.0.coming_soon', true);
    $this->getJson(route('store.products.index'))->assertOk()->assertJsonPath('data.0.coming_soon', true)->assertJsonPath('data.0.is_available', false);
    $this->getJson(route('store.products.show', $product->slug))->assertOk()->assertJsonPath('data.coming_soon', true)->assertJsonPath('data.is_available', false);
    expect(AuditLog::query()->where('action', 'product.updated')->sole())
        ->before->toBe(['coming_soon' => false])
        ->after->toBe(['coming_soon' => true]);
});

it('is off for a new product unless sent', function () {
    $input = ['category_id' => Category::factory()->create()->id, 'name_ar' => 'منتج'];

    $this->postJson(route('admin.products.store'), $input)->assertCreated()->assertJsonPath('data.coming_soon', false);
    $this->postJson(route('admin.products.store'), [...$input, 'coming_soon' => true])->assertCreated()->assertJsonPath('data.coming_soon', true);
});

it('stays off for a product that is available, without an audit row', function () {
    $product = Product::factory()->published()->create();

    $this->patchJson(route('admin.products.update', $product), ['coming_soon' => true])->assertOk()->assertJsonPath('data.coming_soon', false);

    expect(AuditLog::query()->where('action', 'product.updated')->exists())->toBeFalse();
    $this->getJson(route('store.products.show', $product->slug))->assertOk()->assertJsonPath('data.coming_soon', false);
});

it('stays while no combination is available, and goes off with the first one that is', function () {
    $product = soldOutProduct(['coming_soon' => true]);
    $other = Variant::factory()->for($product)->create(['combination_key' => 'other', 'is_available' => false]);

    $this->patchJson(route('admin.products.update', $product), ['name_ar' => 'اسم جديد'])->assertOk()->assertJsonPath('data.coming_soon', true);

    $this->putJson(route('admin.products.variants', $product), ['variants' => [['id' => $other->id, 'is_available' => true]]])->assertOk();
    expect($product->fresh())->is_available->toBeTrue()->coming_soon->toBeFalse();
});

it('goes off when the product is available again, and does not come back when it runs out', function (Closure $restock) {
    $product = soldOutProduct(['coming_soon' => true]);

    $restock->call($this, $product);
    expect($product->fresh())->is_available->toBeTrue()->coming_soon->toBeFalse();

    $this->patchJson(route('admin.variants.availability', $product->variants()->sole()), ['is_available' => false])->assertOk();
    expect($product->fresh())->is_available->toBeFalse()->coming_soon->toBeFalse();
})->with([
    'new stock' => [function (Product $product) {
        $this->putJson(route('admin.products.variants', $product), ['variants' => [['id' => $product->variants()->sole()->id, 'stock_qty' => 4]]])->assertOk();
    }],
    'marked by hand' => [function (Product $product) {
        $this->patchJson(route('admin.variants.availability', $product->variants()->sole()), ['is_available' => true])->assertOk();
    }],
    'a cancelled order' => [function (Product $product) {
        $order = Order::factory()->create(['status' => OrderStatus::Confirmed]);
        OrderItem::factory()->create([
            'order_id' => $order->id, 'product_id' => $product->id, 'variant_id' => $product->variants()->sole()->id, 'qty' => 1, 'stock_taken' => 1,
        ]);
        $this->postJson(route('admin.orders.cancel', $order), ['reason' => 'الزبون ألغى'])->assertOk();
    }],
]);

it('still cannot be ordered', function () {
    $product = soldOutProduct(['coming_soon' => true]);

    $this->getJson(route('store.products.index'))->assertOk()->assertJsonPath('data.0.quick_add_variant_id', null);
    $this->getJson(route('store.products.index', ['available' => 1]))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.latest', []);
});

it('refreshes the same pages as a change of availability', function () {
    config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
    Queue::fake([RevalidateStorefront::class]);
    $product = soldOutProduct();

    $this->patchJson(route('admin.products.update', $product), ['coming_soon' => true])->assertOk();

    Queue::assertPushed(RevalidateStorefront::class, function (RevalidateStorefront $job) use ($product): bool {
        expect($job->tags)->toEqualCanonicalizing(['home', "product:{$product->id}", "category:{$product->category_id}"]);

        return true;
    });
});
