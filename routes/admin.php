<?php

use App\Auth\Abilities;
use App\Enums\PageKey;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\AuthController;
use App\Http\Controllers\Api\V1\Admin\BannerController;
use App\Http\Controllers\Api\V1\Admin\BrandController;
use App\Http\Controllers\Api\V1\Admin\CategoryController;
use App\Http\Controllers\Api\V1\Admin\CouponController;
use App\Http\Controllers\Api\V1\Admin\CustomerController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\LocationController;
use App\Http\Controllers\Api\V1\Admin\NotificationController;
use App\Http\Controllers\Api\V1\Admin\OptionTypeController;
use App\Http\Controllers\Api\V1\Admin\OptionValueController;
use App\Http\Controllers\Api\V1\Admin\OrderController;
use App\Http\Controllers\Api\V1\Admin\PageController;
use App\Http\Controllers\Api\V1\Admin\ProductController;
use App\Http\Controllers\Api\V1\Admin\ProductImageController;
use App\Http\Controllers\Api\V1\Admin\ProductRequestController;
use App\Http\Controllers\Api\V1\Admin\SettingsController;
use App\Http\Controllers\Api\V1\Admin\StaffController;
use App\Http\Controllers\Api\V1\Admin\TestimonialController;
use App\Http\Controllers\Api\V1\Admin\TraderController;
use App\Http\Controllers\Api\V1\Admin\UploadController;
use App\Http\Controllers\Api\V1\Admin\VariantController;
use Illuminate\Support\Facades\Route;

/*
| Admin panel API — mounted under /api/v1/admin with the "api" middleware group
| and route names prefixed with "admin." (see bootstrap/app.php).
*/

Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function () {
    Route::post('login', 'login')->middleware('throttle:login')->name('login');
    Route::post('forgot-password', 'forgotPassword')->middleware('throttle:admin-auth')->name('forgot-password');
    Route::post('reset-password', 'resetPassword')->middleware('throttle:admin-auth')->name('reset-password');

    Route::post('logout', 'logout')->middleware('admin.auth')->name('logout');
});

// Protected panel routes: `admin.auth` plus `can:<ability>` (see App\Auth\Abilities),
// except auth, me and notifications.
Route::middleware('admin.auth')->group(function () {
    Route::get('me', [AuthController::class, 'me'])->name('me');
    Route::put('me/password', [AuthController::class, 'changePassword'])->name('me.password');

    Route::controller(NotificationController::class)->prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('read-all', 'readAll')->name('read-all');
        Route::post('{id}/read', 'read')->whereNumber('id')->name('read');
    });
});

// The home page: what waits for action, and sales with dashboard.sales.
Route::middleware(['admin.auth', 'can:'.Abilities::ORDERS_MANAGE])->get('dashboard', [DashboardController::class, 'show'])->name('dashboard');

// Catalog: categories, brands, option types and values.
Route::middleware(['admin.auth', 'can:'.Abilities::CATALOG_MANAGE])->group(function () {
    Route::controller(CategoryController::class)->prefix('categories')->name('categories.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('sort', 'sort')->name('sort');
        Route::get('{category}', 'show')->whereNumber('category')->name('show');
        Route::patch('{category}', 'update')->whereNumber('category')->name('update');
        Route::delete('{category}', 'destroy')->whereNumber('category')->middleware('can:'.Abilities::CATALOG_DELETE)->name('destroy');
    });

    Route::controller(BrandController::class)->prefix('brands')->name('brands.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('sort', 'sort')->name('sort');
        Route::get('{brand}', 'show')->whereNumber('brand')->name('show');
        Route::patch('{brand}', 'update')->whereNumber('brand')->name('update');
        Route::delete('{brand}', 'destroy')->whereNumber('brand')->middleware('can:'.Abilities::CATALOG_DELETE)->name('destroy');
    });

    Route::controller(OptionTypeController::class)->prefix('option-types')->name('option-types.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('sort', 'sort')->name('sort');
        Route::patch('{optionType}', 'update')->whereNumber('optionType')->name('update');
        Route::delete('{optionType}', 'destroy')->whereNumber('optionType')->middleware('can:'.Abilities::CATALOG_DELETE)->name('destroy');
    });

    Route::controller(OptionValueController::class)->prefix('option-types/{optionType}/values')->name('option-types.values.')
        ->whereNumber('optionType')->scopeBindings()->group(function () {
            Route::post('/', 'store')->name('store');
            Route::put('sort', 'sort')->name('sort');
            Route::patch('{value}', 'update')->whereNumber('value')->name('update');
            Route::delete('{value}', 'destroy')->whereNumber('value')->middleware('can:'.Abilities::CATALOG_DELETE)->name('destroy');
        });
});

// Products.
Route::middleware(['admin.auth', 'can:'.Abilities::PRODUCTS_MANAGE])->controller(ProductController::class)
    ->prefix('products')->name('products.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        // Several products at once (REQ11): {ids: [...]}, at most ProductService::BULK_MAX.
        Route::patch('visibility', 'bulkVisibility')->name('bulk-visibility');
        Route::patch('category', 'bulkCategory')->name('bulk-category');
        Route::delete('/', 'bulkDestroy')->middleware('can:'.Abilities::CATALOG_DELETE)->name('bulk-destroy');
        Route::get('{product}', 'show')->whereNumber('product')->name('show');
        Route::patch('{product}', 'update')->whereNumber('product')->name('update');
        Route::delete('{product}', 'destroy')->whereNumber('product')->middleware('can:'.Abilities::CATALOG_DELETE)->name('destroy');
        Route::post('{product}/duplicate', 'duplicate')->whereNumber('product')->name('duplicate');
        Route::patch('{product}/visibility', 'visibility')->whereNumber('product')->name('visibility');
        Route::put('{product}/options', 'options')->whereNumber('product')->name('options');
        Route::put('{product}/variants', 'variants')->whereNumber('product')->name('variants');
    });

Route::middleware(['admin.auth', 'can:'.Abilities::PRODUCTS_MANAGE])
    ->patch('variants/{variant}/availability', [VariantController::class, 'availability'])
    ->whereNumber('variant')
    ->name('variants.availability');

Route::middleware(['admin.auth', 'can:'.Abilities::PRODUCTS_MANAGE])->controller(ProductImageController::class)
    ->prefix('products/{product}/images')->whereNumber('product')->name('products.images.')->scopeBindings()
    ->group(function () {
        Route::post('/', 'store')->name('store');
        Route::put('sort', 'sort')->name('sort');
        Route::patch('{image}', 'update')->whereNumber('image')->name('update');
        Route::delete('{image}', 'destroy')->whereNumber('image')->name('destroy');
    });

// The ability depends on the purpose (see UploadRequest).
Route::middleware('admin.auth')->post('uploads', [UploadController::class, 'store'])->name('uploads.store');

// Coupons.
Route::middleware(['admin.auth', 'can:'.Abilities::COUPONS_MANAGE])->controller(CouponController::class)
    ->prefix('coupons')->name('coupons.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('code-available', 'codeAvailable')->name('code-available');
        Route::get('{coupon}', 'show')->whereNumber('coupon')->name('show');
        Route::patch('{coupon}', 'update')->whereNumber('coupon')->name('update');
        Route::delete('{coupon}', 'destroy')->whereNumber('coupon')->name('destroy');
        Route::get('{coupon}/usages', 'usages')->whereNumber('coupon')->name('usages');
    });

// Orders.
Route::middleware(['admin.auth', 'can:'.Abilities::ORDERS_MANAGE])->controller(OrderController::class)
    ->prefix('orders')->name('orders.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{order}', 'show')->whereNumber('order')->name('show');
        Route::post('{order}/confirm', 'confirm')->whereNumber('order')->name('confirm');
        Route::post('{order}/reject-receipt', 'rejectReceipt')->whereNumber('order')->name('reject-receipt');
        Route::post('{order}/advance', 'advance')->whereNumber('order')->name('advance');
        Route::post('{order}/revert', 'revert')->whereNumber('order')->middleware('can:'.Abilities::ORDERS_REVERT)->name('revert');
        Route::post('{order}/cancel', 'cancel')->whereNumber('order')->name('cancel');
        Route::post('{order}/unmark-fraud', 'unmarkFraud')->whereNumber('order')->middleware('can:'.Abilities::ORDERS_REVERT)->name('unmark-fraud');
        Route::post('{order}/notes', 'addNote')->whereNumber('order')->name('notes.store');
        Route::get('{order}/receipts/{receiptId}', 'receiptUrl')->whereNumber(['order', 'receiptId'])->name('receipts.show');
    });

// Customers: viewing, blocking (and correcting the email, the owner only) and converting to a
// trader. {id} is the user's id.
Route::middleware('admin.auth')->controller(CustomerController::class)->prefix('customers')->name('customers.')
    ->whereNumber('id')->group(function () {
        Route::middleware('can:'.Abilities::CUSTOMERS_VIEW)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{id}', 'show')->name('show');
        });
        Route::middleware('can:'.Abilities::CUSTOMERS_BLOCK)->group(function () {
            Route::post('{id}/block', 'block')->name('block');
            Route::post('{id}/unblock', 'unblock')->name('unblock');
            Route::put('{id}/email', 'changeEmail')->name('email');
        });
        Route::post('{id}/convert-to-trader', 'convertToTrader')->middleware('can:'.Abilities::TRADERS_MANAGE)->name('convert-to-trader');
    });

// Products customers asked for (REQ20).
Route::middleware(['admin.auth', 'can:'.Abilities::ORDERS_MANAGE])->controller(ProductRequestController::class)
    ->prefix('product-requests')->name('product-requests.')->whereNumber('productRequest')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::patch('{productRequest}', 'update')->name('update');
        Route::delete('{productRequest}', 'destroy')->name('destroy');
    });

// Traders. {id} is the user's id.
Route::middleware(['admin.auth', 'can:'.Abilities::TRADERS_MANAGE])->controller(TraderController::class)
    ->prefix('traders')->name('traders.')->whereNumber('id')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{id}', 'show')->name('show');
        Route::post('{id}/approve', 'approve')->name('approve');
        Route::post('{id}/reject', 'reject')->name('reject');
        Route::post('{id}/suspend', 'suspend')->name('suspend');
        Route::post('{id}/reactivate', 'reactivate')->name('reactivate');
    });

// Locations: governorates and districts.
Route::middleware(['admin.auth', 'can:'.Abilities::LOCATIONS_MANAGE])->controller(LocationController::class)->group(function () {
    Route::get('governorates', 'governorates')->name('governorates.index');
    Route::patch('governorates/{governorate}', 'updateGovernorate')->whereNumber('governorate')->name('governorates.update');

    Route::prefix('districts')->name('districts.')->group(function () {
        Route::get('/', 'districts')->name('index');
        Route::post('/', 'storeDistrict')->name('store');
        Route::get('custom', 'customDistricts')->name('custom');
        Route::post('custom/ignore', 'ignoreCustomDistrict')->name('custom.ignore');
        Route::delete('custom/ignore', 'restoreCustomDistrict')->name('custom.restore');
        Route::put('sort', 'sortDistricts')->name('sort');
        Route::post('{district}/merge', 'mergeDistrict')->whereNumber('district')->name('merge');
        Route::patch('{district}', 'updateDistrict')->whereNumber('district')->name('update');
        Route::delete('{district}', 'destroyDistrict')->whereNumber('district')->name('destroy');
    });
});

// Content: banners, customer reviews and the static pages.
Route::middleware(['admin.auth', 'can:'.Abilities::CONTENT_MANAGE])->group(function () {
    Route::controller(BannerController::class)->prefix('banners')->name('banners.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('sort', 'sort')->name('sort');
        Route::patch('{banner}', 'update')->whereNumber('banner')->name('update');
        Route::delete('{banner}', 'destroy')->whereNumber('banner')->name('destroy');
    });

    Route::controller(TestimonialController::class)->prefix('testimonials')->name('testimonials.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('sort', 'sort')->name('sort');
        Route::patch('{testimonial}', 'update')->whereNumber('testimonial')->name('update');
        Route::delete('{testimonial}', 'destroy')->whereNumber('testimonial')->name('destroy');
    });

    Route::controller(PageController::class)->prefix('pages')->name('pages.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{key}', 'show')->whereIn('key', PageKey::values())->name('show');
        Route::put('{key}', 'update')->whereIn('key', PageKey::values())->name('update');
    });
});

// Settings: store info, payment methods, the ShamCash account, the announcement bar and the exchange rate.
Route::middleware(['admin.auth', 'can:'.Abilities::SETTINGS_MANAGE])->controller(SettingsController::class)
    ->prefix('settings')->name('settings.')->group(function () {
        Route::get('store', 'store')->name('store');
        Route::put('store', 'updateStore')->name('store.update');
        Route::get('payments', 'payments')->name('payments');
        Route::put('payments', 'updatePayments')->name('payments.update');
        Route::get('shamcash', 'shamcash')->name('shamcash');
        Route::put('shamcash', 'updateShamcash')->name('shamcash.update');
        Route::get('announcement', 'announcement')->name('announcement');
        Route::put('announcement', 'updateAnnouncement')->name('announcement.update');
        Route::get('exchange-rate', 'exchangeRate')->name('exchange-rate');
        Route::put('exchange-rate', 'updateExchangeRate')->name('exchange-rate.update');
        Route::post('exchange-rate/refresh', 'refreshExchangeRate')->name('exchange-rate.refresh');
    });

// Staff accounts: the owner only. {id} is the user's id.
Route::middleware(['admin.auth', 'can:'.Abilities::STAFF_MANAGE])->controller(StaffController::class)
    ->prefix('staff')->name('staff.')->whereNumber('id')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('{id}/disable', 'disable')->name('disable');
        Route::post('{id}/enable', 'enable')->name('enable');
        Route::post('{id}/resend-invite', 'resendInvite')->name('resend-invite');
        Route::patch('{id}', 'update')->name('update');
        Route::delete('{id}', 'destroy')->name('destroy');
        Route::post('{id}/invite-link', 'inviteLink')->name('invite-link');
    });

// The audit log: read only, the owner.
Route::middleware(['admin.auth', 'can:'.Abilities::AUDIT_VIEW])->get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
Route::middleware(['admin.auth', 'can:'.Abilities::AUDIT_VIEW])->get('audit-logs/export', [AuditLogController::class, 'export'])->name('audit-logs.export');
// Any panel account: the "owner only" page reports itself (REQ14).
Route::middleware(['admin.auth', 'throttle:30,1'])->post('audit-logs/access-denied', [AuditLogController::class, 'accessDenied'])->name('audit-logs.access-denied');
