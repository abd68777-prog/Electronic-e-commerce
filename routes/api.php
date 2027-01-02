<?php

use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\Store\AccountController;
use App\Http\Controllers\Api\V1\Store\AddressController;
use App\Http\Controllers\Api\V1\Store\AuthController;
use App\Http\Controllers\Api\V1\Store\CartController;
use App\Http\Controllers\Api\V1\Store\CatalogController;
use App\Http\Controllers\Api\V1\Store\CheckoutController;
use App\Http\Controllers\Api\V1\Store\ContentController;
use App\Http\Controllers\Api\V1\Store\OrderController;
use App\Http\Controllers\Api\V1\Store\ProductRequestController;
use App\Http\Controllers\Api\V1\Store\SearchController;
use App\Http\Middleware\EnsureMonitorKey;
use App\Services\Media\PrivateFileService;
use Illuminate\Support\Facades\Route;

/*
| Store API — mounted under /api/v1 (see bootstrap/app.php).
| Admin panel routes live in routes/admin.php under /api/v1/admin.
|
| Protected store routes use the `store.auth` middleware group (store token, customer or trader,
| not blocked). Public routes that price for the viewer use `store.optional`.
*/

// Temporary health check for T01; remove once real store routes exist.
Route::get('__ping', fn () => response()->json(['data' => ['pong' => true]]))->name('ping');

// The developers' monitoring (MON1). Neither route is throttled: the limits are counted in the
// database, and /health has to answer while the database is down.
Route::controller(HealthController::class)->prefix('health')->name('health.')->group(function () {
    Route::get('/', 'show')->name('show');
    Route::get('metrics', 'metrics')->middleware(EnsureMonitorKey::class)->name('metrics');
});

// Public catalog. A store token is optional: an approved trader sees wholesale prices.
Route::middleware('store.optional')->controller(CatalogController::class)->group(function () {
    Route::get('home', 'home')->name('store.home');
    Route::get('categories', 'categories')->name('store.categories.index');
    Route::get('categories/{slug}', 'category')->name('store.categories.show');
    Route::get('categories/{slug}/products', 'categoryProducts')->name('store.categories.products');
    Route::get('categories/{slug}/facets', 'categoryFacets')->name('store.categories.facets');
    Route::get('brands/{slug}', 'brand')->name('store.brands.show');
    Route::get('brands/{slug}/products', 'brandProducts')->name('store.brands.products');
    Route::get('brands/{slug}/facets', 'brandFacets')->name('store.brands.facets');
    Route::get('products', 'allProducts')->name('store.products.index');
    Route::get('products/facets', 'allFacets')->name('store.products.facets');
    Route::get('products/{slug}', 'product')->name('store.products.show');
});

// Search: 60 requests a minute per IP for results and facets (the storefront server has its own
// allowance, REQ20), 120 for suggestions.
Route::middleware('store.optional')->controller(SearchController::class)->prefix('search')->name('store.search.')->group(function () {
    Route::get('/', 'index')->middleware('throttle:storefront-search')->name('index');
    Route::get('facets', 'facets')->middleware('throttle:storefront-search')->name('facets');
    Route::get('suggest', 'suggest')->middleware('throttle:store-suggest')->name('suggest');
});

// Barcode scan: 30 lookups a minute per IP.
Route::get('barcode/{code}', [SearchController::class, 'barcode'])->middleware('throttle:barcode-lookup')->name('store.barcode');

// Public content: static pages, store settings and the sitemap.
Route::controller(ContentController::class)->name('store.')->group(function () {
    Route::get('pages/{key}', 'page')->name('pages.show');
    Route::get('settings/public', 'settings')->name('settings.public');
    Route::get('sitemap', 'sitemap')->name('sitemap');
});

Route::prefix('auth')->name('store.auth.')->controller(AuthController::class)->group(function () {
    Route::post('register', 'register')->middleware('throttle:store-auth')->name('register');
    Route::post('login', 'login')->middleware('throttle:login')->name('login');
    Route::post('forgot-password', 'forgotPassword')->middleware('throttle:store-auth')->name('forgot-password');
    Route::post('reset-password', 'resetPassword')->middleware('throttle:store-auth')->name('reset-password');

    Route::post('logout', 'logout')->middleware('store.auth')->name('logout');
});

Route::middleware('store.auth')->prefix('me')->name('store.me.')->group(function () {
    Route::controller(AccountController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::patch('/', 'update')->name('update');
        Route::put('password', 'changePassword')->name('password');
        Route::put('email', 'changeEmail')->name('email');
        Route::get('trader', 'trader')->name('trader');
        Route::post('trader-application', 'applyAsTrader')->name('trader-application');
    });

    Route::controller(AddressController::class)->prefix('addresses')->name('addresses.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('{address}', 'show')->whereNumber('address')->name('show');
        Route::patch('{address}', 'update')->whereNumber('address')->name('update');
        Route::delete('{address}', 'destroy')->whereNumber('address')->name('destroy');
    });
});

// Cart: the guest preview is public (priced at retail); the account cart needs a store token.
Route::controller(CartController::class)->prefix('cart')->name('store.cart.')->group(function () {
    Route::post('preview', 'preview')->middleware('throttle:store-search')->name('preview');

    Route::middleware('store.auth')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('items', 'add')->name('items.store');
        Route::patch('items/{id}', 'update')->whereNumber('id')->name('items.update');
        Route::delete('items/{id}', 'destroy')->whereNumber('id')->name('items.destroy');
        Route::delete('unavailable', 'destroyUnavailable')->name('unavailable');
        Route::post('merge', 'merge')->name('merge');
    });
});

// Checkout: payment details and the summary quote (30 quotes a minute per user).
Route::middleware('store.auth')->controller(CheckoutController::class)->prefix('checkout')->name('store.checkout.')->group(function () {
    Route::get('payment-info', 'paymentInfo')->name('payment-info');
    Route::post('quote', 'quote')->middleware('throttle:checkout-quote')->name('quote');
});

// Orders: placing one is limited to 10 a minute per user.
Route::middleware('store.auth')->controller(OrderController::class)->prefix('orders')->name('store.orders.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:place-order')->name('store');
    Route::get('{number}', 'show')->name('show');
    Route::post('{number}/receipts', 'uploadReceipt')->name('receipts.store');
    Route::post('{number}/cancel', 'cancel')->name('cancel');
    Route::get('{number}/receipts/{id}', 'receiptUrl')->whereNumber('id')->name('receipts.show');
});

// A product the store does not have (REQ20): 5 a day per account, counted by ProductRequestService.
Route::post('product-requests', [ProductRequestController::class, 'store'])->middleware('store.auth')->name('store.product-requests.store');

// Private files (receipts, trader documents, pictures of product requests) behind a five-minute signed link.
Route::get('files/{type}/{id}', [FileController::class, 'show'])
    ->middleware('signed:relative')
    ->where('type', implode('|', PrivateFileService::TYPES))
    ->whereNumber('id')
    ->name('files.show');
