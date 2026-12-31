<?php

use App\Auth\Abilities;
use App\Enums\TraderStatus;
use App\Models\AdminNotification;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Models\ProductImage;
use App\Models\ProductRequest;
use App\Models\Testimonial;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Smartlife\Locations\Models\District;
use Smartlife\Locations\Models\Governorate;

/*
| T30: the permission matrix. Every admin route behind admin.auth, with the abilities its
| `can:` middleware asks for (DELETE in the catalog also asks for catalog.delete).
*/
/**
 * @return array<string, array{string, string, list<string>}>
 */
function adminRouteMatrix(): array
{
    return [
        'GET admin/audit-logs/export' => ['GET', 'admin/audit-logs/export', ['audit.view']],
        'GET admin/audit-logs' => ['GET', 'admin/audit-logs', ['audit.view']],
        'POST admin/audit-logs/access-denied' => ['POST', 'admin/audit-logs/access-denied', []],
        'POST admin/auth/logout' => ['POST', 'admin/auth/logout', []],
        'GET admin/banners' => ['GET', 'admin/banners', ['content.manage']],
        'POST admin/banners' => ['POST', 'admin/banners', ['content.manage']],
        'PUT admin/banners/sort' => ['PUT', 'admin/banners/sort', ['content.manage']],
        'PATCH admin/banners/{banner}' => ['PATCH', 'admin/banners/{banner}', ['content.manage']],
        'DELETE admin/banners/{banner}' => ['DELETE', 'admin/banners/{banner}', ['content.manage']],
        'GET admin/brands' => ['GET', 'admin/brands', ['catalog.manage']],
        'POST admin/brands' => ['POST', 'admin/brands', ['catalog.manage']],
        'PUT admin/brands/sort' => ['PUT', 'admin/brands/sort', ['catalog.manage']],
        'GET admin/brands/{brand}' => ['GET', 'admin/brands/{brand}', ['catalog.manage']],
        'PATCH admin/brands/{brand}' => ['PATCH', 'admin/brands/{brand}', ['catalog.manage']],
        'DELETE admin/brands/{brand}' => ['DELETE', 'admin/brands/{brand}', ['catalog.manage', 'catalog.delete']],
        'GET admin/categories' => ['GET', 'admin/categories', ['catalog.manage']],
        'POST admin/categories' => ['POST', 'admin/categories', ['catalog.manage']],
        'PUT admin/categories/sort' => ['PUT', 'admin/categories/sort', ['catalog.manage']],
        'GET admin/categories/{category}' => ['GET', 'admin/categories/{category}', ['catalog.manage']],
        'PATCH admin/categories/{category}' => ['PATCH', 'admin/categories/{category}', ['catalog.manage']],
        'DELETE admin/categories/{category}' => ['DELETE', 'admin/categories/{category}', ['catalog.manage', 'catalog.delete']],
        'GET admin/coupons' => ['GET', 'admin/coupons', ['coupons.manage']],
        'GET admin/coupons/code-available' => ['GET', 'admin/coupons/code-available', ['coupons.manage']],
        'POST admin/coupons' => ['POST', 'admin/coupons', ['coupons.manage']],
        'GET admin/coupons/{coupon}' => ['GET', 'admin/coupons/{coupon}', ['coupons.manage']],
        'PATCH admin/coupons/{coupon}' => ['PATCH', 'admin/coupons/{coupon}', ['coupons.manage']],
        'DELETE admin/coupons/{coupon}' => ['DELETE', 'admin/coupons/{coupon}', ['coupons.manage']],
        'GET admin/coupons/{coupon}/usages' => ['GET', 'admin/coupons/{coupon}/usages', ['coupons.manage']],
        'GET admin/customers' => ['GET', 'admin/customers', ['customers.view']],
        'GET admin/customers/{id}' => ['GET', 'admin/customers/{id}', ['customers.view']],
        'POST admin/customers/{id}/block' => ['POST', 'admin/customers/{id}/block', ['customers.block']],
        'POST admin/customers/{id}/convert-to-trader' => ['POST', 'admin/customers/{id}/convert-to-trader', ['traders.manage']],
        'POST admin/customers/{id}/unblock' => ['POST', 'admin/customers/{id}/unblock', ['customers.block']],
        'PUT admin/customers/{id}/email' => ['PUT', 'admin/customers/{id}/email', ['customers.block']],
        'GET admin/dashboard' => ['GET', 'admin/dashboard', ['orders.manage']],
        'GET admin/districts' => ['GET', 'admin/districts', ['locations.manage']],
        'POST admin/districts' => ['POST', 'admin/districts', ['locations.manage']],
        'GET admin/districts/custom' => ['GET', 'admin/districts/custom', ['locations.manage']],
        'POST admin/districts/custom/ignore' => ['POST', 'admin/districts/custom/ignore', ['locations.manage']],
        'DELETE admin/districts/custom/ignore' => ['DELETE', 'admin/districts/custom/ignore', ['locations.manage']],
        'POST admin/districts/{district}/merge' => ['POST', 'admin/districts/{district}/merge', ['locations.manage']],
        'PUT admin/districts/sort' => ['PUT', 'admin/districts/sort', ['locations.manage']],
        'PATCH admin/districts/{district}' => ['PATCH', 'admin/districts/{district}', ['locations.manage']],
        'DELETE admin/districts/{district}' => ['DELETE', 'admin/districts/{district}', ['locations.manage']],
        'GET admin/governorates' => ['GET', 'admin/governorates', ['locations.manage']],
        'PATCH admin/governorates/{governorate}' => ['PATCH', 'admin/governorates/{governorate}', ['locations.manage']],
        'GET admin/me' => ['GET', 'admin/me', []],
        'PUT admin/me/password' => ['PUT', 'admin/me/password', []],
        'GET admin/notifications' => ['GET', 'admin/notifications', []],
        'POST admin/notifications/read-all' => ['POST', 'admin/notifications/read-all', []],
        'POST admin/notifications/{id}/read' => ['POST', 'admin/notifications/{id}/read', []],
        'GET admin/option-types' => ['GET', 'admin/option-types', ['catalog.manage']],
        'POST admin/option-types' => ['POST', 'admin/option-types', ['catalog.manage']],
        'PUT admin/option-types/sort' => ['PUT', 'admin/option-types/sort', ['catalog.manage']],
        'PATCH admin/option-types/{optionType}' => ['PATCH', 'admin/option-types/{optionType}', ['catalog.manage']],
        'DELETE admin/option-types/{optionType}' => ['DELETE', 'admin/option-types/{optionType}', ['catalog.manage', 'catalog.delete']],
        'POST admin/option-types/{optionType}/values' => ['POST', 'admin/option-types/{optionType}/values', ['catalog.manage']],
        'PUT admin/option-types/{optionType}/values/sort' => ['PUT', 'admin/option-types/{optionType}/values/sort', ['catalog.manage']],
        'PATCH admin/option-types/{optionType}/values/{value}' => ['PATCH', 'admin/option-types/{optionType}/values/{value}', ['catalog.manage']],
        'DELETE admin/option-types/{optionType}/values/{value}' => ['DELETE', 'admin/option-types/{optionType}/values/{value}', ['catalog.manage', 'catalog.delete']],
        'GET admin/orders' => ['GET', 'admin/orders', ['orders.manage']],
        'GET admin/orders/{order}' => ['GET', 'admin/orders/{order}', ['orders.manage']],
        'POST admin/orders/{order}/advance' => ['POST', 'admin/orders/{order}/advance', ['orders.manage']],
        'POST admin/orders/{order}/cancel' => ['POST', 'admin/orders/{order}/cancel', ['orders.manage']],
        'POST admin/orders/{order}/confirm' => ['POST', 'admin/orders/{order}/confirm', ['orders.manage']],
        'POST admin/orders/{order}/notes' => ['POST', 'admin/orders/{order}/notes', ['orders.manage']],
        'GET admin/orders/{order}/receipts/{receiptId}' => ['GET', 'admin/orders/{order}/receipts/{receiptId}', ['orders.manage']],
        'POST admin/orders/{order}/reject-receipt' => ['POST', 'admin/orders/{order}/reject-receipt', ['orders.manage']],
        'POST admin/orders/{order}/revert' => ['POST', 'admin/orders/{order}/revert', ['orders.manage', 'orders.revert']],
        'POST admin/orders/{order}/unmark-fraud' => ['POST', 'admin/orders/{order}/unmark-fraud', ['orders.manage', 'orders.revert']],
        'GET admin/pages' => ['GET', 'admin/pages', ['content.manage']],
        'GET admin/pages/{key}' => ['GET', 'admin/pages/{key}', ['content.manage']],
        'PUT admin/pages/{key}' => ['PUT', 'admin/pages/{key}', ['content.manage']],
        'GET admin/products' => ['GET', 'admin/products', ['products.manage']],
        'POST admin/products' => ['POST', 'admin/products', ['products.manage']],
        'PATCH admin/products/visibility' => ['PATCH', 'admin/products/visibility', ['products.manage']],
        'PATCH admin/products/category' => ['PATCH', 'admin/products/category', ['products.manage']],
        'DELETE admin/products' => ['DELETE', 'admin/products', ['products.manage', 'catalog.delete']],
        'GET admin/products/{product}' => ['GET', 'admin/products/{product}', ['products.manage']],
        'PATCH admin/products/{product}' => ['PATCH', 'admin/products/{product}', ['products.manage']],
        'DELETE admin/products/{product}' => ['DELETE', 'admin/products/{product}', ['products.manage', 'catalog.delete']],
        'POST admin/products/{product}/duplicate' => ['POST', 'admin/products/{product}/duplicate', ['products.manage']],
        'POST admin/products/{product}/images' => ['POST', 'admin/products/{product}/images', ['products.manage']],
        'PUT admin/products/{product}/images/sort' => ['PUT', 'admin/products/{product}/images/sort', ['products.manage']],
        'PATCH admin/products/{product}/images/{image}' => ['PATCH', 'admin/products/{product}/images/{image}', ['products.manage']],
        'DELETE admin/products/{product}/images/{image}' => ['DELETE', 'admin/products/{product}/images/{image}', ['products.manage']],
        'PUT admin/products/{product}/options' => ['PUT', 'admin/products/{product}/options', ['products.manage']],
        'PUT admin/products/{product}/variants' => ['PUT', 'admin/products/{product}/variants', ['products.manage']],
        'PATCH admin/products/{product}/visibility' => ['PATCH', 'admin/products/{product}/visibility', ['products.manage']],
        'GET admin/settings/announcement' => ['GET', 'admin/settings/announcement', ['settings.manage']],
        'PUT admin/settings/announcement' => ['PUT', 'admin/settings/announcement', ['settings.manage']],
        'GET admin/settings/exchange-rate' => ['GET', 'admin/settings/exchange-rate', ['settings.manage']],
        'PUT admin/settings/exchange-rate' => ['PUT', 'admin/settings/exchange-rate', ['settings.manage']],
        'POST admin/settings/exchange-rate/refresh' => ['POST', 'admin/settings/exchange-rate/refresh', ['settings.manage']],
        'GET admin/settings/payments' => ['GET', 'admin/settings/payments', ['settings.manage']],
        'PUT admin/settings/payments' => ['PUT', 'admin/settings/payments', ['settings.manage']],
        'GET admin/settings/shamcash' => ['GET', 'admin/settings/shamcash', ['settings.manage']],
        'PUT admin/settings/shamcash' => ['PUT', 'admin/settings/shamcash', ['settings.manage']],
        'GET admin/settings/store' => ['GET', 'admin/settings/store', ['settings.manage']],
        'PUT admin/settings/store' => ['PUT', 'admin/settings/store', ['settings.manage']],
        'GET admin/staff' => ['GET', 'admin/staff', ['staff.manage']],
        'POST admin/staff' => ['POST', 'admin/staff', ['staff.manage']],
        'PATCH admin/staff/{id}' => ['PATCH', 'admin/staff/{id}', ['staff.manage']],
        'DELETE admin/staff/{id}' => ['DELETE', 'admin/staff/{id}', ['staff.manage']],
        'POST admin/staff/{id}/invite-link' => ['POST', 'admin/staff/{id}/invite-link', ['staff.manage']],
        'POST admin/staff/{id}/disable' => ['POST', 'admin/staff/{id}/disable', ['staff.manage']],
        'POST admin/staff/{id}/enable' => ['POST', 'admin/staff/{id}/enable', ['staff.manage']],
        'POST admin/staff/{id}/resend-invite' => ['POST', 'admin/staff/{id}/resend-invite', ['staff.manage']],
        'GET admin/testimonials' => ['GET', 'admin/testimonials', ['content.manage']],
        'POST admin/testimonials' => ['POST', 'admin/testimonials', ['content.manage']],
        'PUT admin/testimonials/sort' => ['PUT', 'admin/testimonials/sort', ['content.manage']],
        'PATCH admin/testimonials/{testimonial}' => ['PATCH', 'admin/testimonials/{testimonial}', ['content.manage']],
        'DELETE admin/testimonials/{testimonial}' => ['DELETE', 'admin/testimonials/{testimonial}', ['content.manage']],
        'GET admin/product-requests' => ['GET', 'admin/product-requests', ['orders.manage']],
        'PATCH admin/product-requests/{productRequest}' => ['PATCH', 'admin/product-requests/{productRequest}', ['orders.manage']],
        'DELETE admin/product-requests/{productRequest}' => ['DELETE', 'admin/product-requests/{productRequest}', ['orders.manage']],
        'GET admin/traders' => ['GET', 'admin/traders', ['traders.manage']],
        'GET admin/traders/{id}' => ['GET', 'admin/traders/{id}', ['traders.manage']],
        'POST admin/traders/{id}/approve' => ['POST', 'admin/traders/{id}/approve', ['traders.manage']],
        'POST admin/traders/{id}/reactivate' => ['POST', 'admin/traders/{id}/reactivate', ['traders.manage']],
        'POST admin/traders/{id}/reject' => ['POST', 'admin/traders/{id}/reject', ['traders.manage']],
        'POST admin/traders/{id}/suspend' => ['POST', 'admin/traders/{id}/suspend', ['traders.manage']],
        'POST admin/uploads' => ['POST', 'admin/uploads', []],
        'PATCH admin/variants/{variant}/availability' => ['PATCH', 'admin/variants/{variant}/availability', ['products.manage']],
    ];
}

dataset('admin routes', adminRouteMatrix());

/*
| Store routes behind store.auth: an admin token is refused there.
*/
dataset('protected store routes', [
    'POST auth/logout' => ['POST', 'auth/logout'],
    'GET cart' => ['GET', 'cart'],
    'POST cart/items' => ['POST', 'cart/items'],
    'PATCH cart/items/{id}' => ['PATCH', 'cart/items/{id}'],
    'DELETE cart/items/{id}' => ['DELETE', 'cart/items/{id}'],
    'POST cart/merge' => ['POST', 'cart/merge'],
    'DELETE cart/unavailable' => ['DELETE', 'cart/unavailable'],
    'GET checkout/payment-info' => ['GET', 'checkout/payment-info'],
    'POST checkout/quote' => ['POST', 'checkout/quote'],
    'GET me' => ['GET', 'me'],
    'PATCH me' => ['PATCH', 'me'],
    'GET me/addresses' => ['GET', 'me/addresses'],
    'POST me/addresses' => ['POST', 'me/addresses'],
    'GET me/addresses/{address}' => ['GET', 'me/addresses/{address}'],
    'PATCH me/addresses/{address}' => ['PATCH', 'me/addresses/{address}'],
    'DELETE me/addresses/{address}' => ['DELETE', 'me/addresses/{address}'],
    'PUT me/password' => ['PUT', 'me/password'],
    'PUT me/email' => ['PUT', 'me/email'],
    'GET me/trader' => ['GET', 'me/trader'],
    'POST me/trader-application' => ['POST', 'me/trader-application'],
    'POST product-requests' => ['POST', 'product-requests'],
    'GET orders' => ['GET', 'orders'],
    'POST orders' => ['POST', 'orders'],
    'GET orders/{number}' => ['GET', 'orders/{number}'],
    'POST orders/{number}/cancel' => ['POST', 'orders/{number}/cancel'],
    'POST orders/{number}/receipts' => ['POST', 'orders/{number}/receipts'],
    'GET orders/{number}/receipts/{id}' => ['GET', 'orders/{number}/receipts/{id}'],
]);

beforeEach(function () {
    Mail::fake();
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');
});

/**
 * Replaces each route parameter with the id (or key) of a real row, so a request that passes
 * the auth checks reaches the controller instead of failing route-model binding with a 404.
 */
function matrixUrl(string $uri): string
{
    $ids = [];

    if (str_contains($uri, '{optionType}')) {
        $value = OptionValue::factory()->create();
        $ids['optionType'] = $value->option_type_id;
        $ids['value'] = $value->id;
    }

    if (str_contains($uri, '{image}')) {
        $image = ProductImage::factory()->create();
        $ids['product'] = $image->product_id;
        $ids['image'] = $image->id;
    }

    if (str_contains($uri, '{receiptId}')) {
        $receipt = PaymentReceipt::factory()->create();
        $ids['order'] = $receipt->order_id;
        $ids['receiptId'] = $receipt->id;
    }

    $ids += [
        'banner' => fn () => Banner::factory()->create()->id,
        'brand' => fn () => Brand::factory()->create()->id,
        'category' => fn () => Category::factory()->create()->id,
        'coupon' => fn () => Coupon::factory()->create()->id,
        'district' => fn () => District::factory()->create()->id,
        'governorate' => fn () => Governorate::factory()->create()->id,
        'order' => fn () => Order::factory()->create()->id,
        'product' => fn () => Variant::factory()->create()->product_id,
        'productRequest' => fn () => ProductRequest::factory()->create()->id,
        'testimonial' => fn () => Testimonial::factory()->create()->id,
        'variant' => fn () => Variant::factory()->create()->id,
        'key' => 'about',
        'id' => fn () => match (true) {
            str_starts_with($uri, 'admin/customers') => User::factory()->customer()->create()->id,
            str_starts_with($uri, 'admin/traders') => User::factory()->trader(TraderStatus::Pending)->create()->id,
            str_starts_with($uri, 'admin/staff') => User::factory()->staff()->create()->id,
            default => AdminNotification::factory()->create()->id,
        },
    ];

    return '/api/v1/'.preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($ids): string {
        $id = $ids[$match[1]];

        return (string) ($id instanceof Closure ? $id() : $id);
    }, $uri);
}

/**
 * Sends the request with the given bearer token (or none), forgetting the user Sanctum
 * resolved for the previous request.
 */
function matrixRequest(string $method, string $url, ?string $token): TestResponse
{
    app('auth')->forgetGuards();
    test()->flushHeaders();

    if ($token !== null) {
        test()->withToken($token);
    }

    return test()->json($method, $url);
}

it('covers every admin route behind admin.auth', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => in_array('admin.auth', $route->gatherMiddleware(), true))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())
            ->reject(fn (string $method) => $method === 'HEAD')
            ->mapWithKeys(fn (string $method) => [
                $method.' '.substr($route->uri(), strlen('api/v1/')) => collect($route->gatherMiddleware())
                    ->filter(fn (string $middleware) => str_starts_with($middleware, 'can:'))
                    ->map(fn (string $middleware) => substr($middleware, 4))
                    ->values()
                    ->all(),
            ]))
        ->sortKeys()
        ->all();

    $matrix = collect(adminRouteMatrix())
        ->mapWithKeys(fn (array $case) => [$case[0].' '.$case[1] => $case[2]])
        ->sortKeys()
        ->all();

    expect($matrix)->toBe($routes);
});

it('enforces the abilities of the admin route', function (string $method, string $uri, array $abilities) {
    $url = matrixUrl($uri);
    $customer = User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken;
    $staff = User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken;
    $owner = User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken;

    matrixRequest($method, $url, null)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    matrixRequest($method, $url, $customer)->assertForbidden();

    $staffResponse = matrixRequest($method, $url, $staff);
    if (array_diff($abilities, Abilities::STAFF) === []) {
        expect($staffResponse->getStatusCode())->not->toBeIn([401, 403, 500]);
    } else {
        $staffResponse->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    }

    expect(matrixRequest($method, $url, $owner)->getStatusCode())->not->toBeIn([401, 403, 500]);
})->with('admin routes');

it('refuses an admin token on protected store routes', function (string $method, string $uri) {
    $owner = User::factory()->owner()->create()->createToken('admin', ['admin'])->plainTextToken;
    $url = '/api/v1/'.preg_replace('/\{\w+\}/', '1', $uri);

    matrixRequest($method, $url, $owner)->assertForbidden();
})->with('protected store routes');
