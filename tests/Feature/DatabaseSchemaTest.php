<?php

use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Address;
use App\Models\AdminNotification;
use App\Models\AuditLog;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\EmailLog;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderNote;
use App\Models\OrderStatusHistory;
use App\Models\Page;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\TraderProfile;
use App\Models\TraderStatusHistory;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\Schema;

it('has a FULLTEXT index on products.search_text', function () {
    $fullTextIndexes = collect(Schema::getIndexes('products'))
        ->filter(fn (array $index) => $index['type'] === 'fulltext');

    expect($fullTextIndexes->pluck('columns')->all())->toContain(['search_text']);
});

it('rejects a second owner account', function () {
    User::factory()->owner()->create();

    expect(fn () => User::factory()->owner()->create())->toThrow(LogicException::class);
});

it('rejects promoting a user to owner while an owner exists', function () {
    User::factory()->owner()->create();
    $staff = User::factory()->staff()->create();

    expect(fn () => $staff->update(['type' => UserType::Owner]))->toThrow(LogicException::class)
        ->and($staff->fresh()->type)->toBe(UserType::Staff);
});

it('numbers the first order SL-10001', function () {
    $order = Order::factory()->create(['id' => 1]);

    expect($order->number)->toBe('SL-10001')
        ->and($order->fresh()->number)->toBe('SL-10001');
});

it('numbers every order as SL- followed by 10000 plus its id', function () {
    $order = Order::factory()->create();

    expect($order->fresh()->number)->toBe('SL-'.(10000 + $order->id));
});

it('stores emails in lower case and coupon codes in upper case', function () {
    $user = User::factory()->create(['email' => ' Ahmad@Example.COM ']);
    $coupon = Coupon::factory()->create(['code' => 'summer10']);

    expect($user->fresh()->email)->toBe('ahmad@example.com')
        ->and($coupon->fresh()->code)->toBe('SUMMER10');
});

it('creates a valid record from every factory', function (string $model) {
    $record = $model::factory()->create();

    expect($record->exists)->toBeTrue()
        ->and($model::query()->whereKey($record->getKey())->exists())->toBeTrue();
})->with([
    'User' => User::class,
    'TraderProfile' => TraderProfile::class,
    'TraderStatusHistory' => TraderStatusHistory::class,
    'Address' => Address::class,
    'Category' => Category::class,
    'Brand' => Brand::class,
    'Product' => Product::class,
    'OptionType' => OptionType::class,
    'OptionValue' => OptionValue::class,
    'Variant' => Variant::class,
    'ProductImage' => ProductImage::class,
    'Cart' => Cart::class,
    'CartItem' => CartItem::class,
    'Order' => Order::class,
    'OrderItem' => OrderItem::class,
    'OrderStatusHistory' => OrderStatusHistory::class,
    'OrderNote' => OrderNote::class,
    'PaymentReceipt' => PaymentReceipt::class,
    'Coupon' => Coupon::class,
    'CouponUsage' => CouponUsage::class,
    'Setting' => Setting::class,
    'Banner' => Banner::class,
    'Page' => Page::class,
    'AdminNotification' => AdminNotification::class,
    'AuditLog' => AuditLog::class,
    'EmailLog' => EmailLog::class,
]);

it('creates a trader with a profile in the requested status', function () {
    $trader = User::factory()->trader(TraderStatus::Pending)->create();

    expect($trader->type)->toBe(UserType::Trader)
        ->and($trader->traderProfile->status)->toBe(TraderStatus::Pending);
});

it('creates a blocked user with the reason and time', function () {
    $user = User::factory()->blocked()->create();

    expect($user->status)->toBe(UserStatus::Blocked)
        ->and($user->blocked_reason)->not->toBeNull()
        ->and($user->blocked_at)->not->toBeNull();
});

it('creates a published product with a category, an image and a priced variant', function () {
    $product = Product::factory()->published()->create()->fresh();

    expect($product->is_visible)->toBeTrue()
        ->and($product->is_publishable)->toBeTrue()
        ->and($product->published_at)->not->toBeNull()
        ->and($product->category)->not->toBeNull()
        ->and($product->images)->toHaveCount(1)
        ->and($product->activeVariants)->toHaveCount(1)
        ->and($product->display_variant_id)->toBe($product->activeVariants->first()->id)
        ->and($product->display_retail_price)->toBe('100.00');
});
