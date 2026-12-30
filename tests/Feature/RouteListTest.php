<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
| T30: the approved API surface. Every route below must exist with this method and path,
| and no other route may exist under /api/v1. The 145 routes of T30 plus those added later:
| GET /__ping (T01 health check), GET /barcode/{code} (barcode scan), the three
| exchange-rate settings routes (FX1), and PUT /me/email, PUT /admin/me/password,
| PUT /admin/customers/{id}/email and POST /admin/orders/{order}/revert (AUDIT1), and
| POST /admin/orders/{order}/unmark-fraud (REQ9), and PATCH /admin/products/visibility,
| PATCH /admin/products/category and DELETE /admin/products (REQ11). REQ13 adds
| GET /admin/coupons/code-available, and ignoring and merging the districts customers typed,
| and correcting, cancelling and copying a staff invitation, and the audit log export. REQ14 adds
| POST /admin/audit-logs/access-denied. The store also lists GET /products and GET /products/facets.
| REQ20 adds the announcement bar settings.
| The signed private-file route of T12 is internal.
*/
const APPROVED_ROUTES = [
    'GET /__ping',
    'GET /admin/audit-logs',
    'POST /admin/audit-logs/access-denied',
    'GET /admin/audit-logs/export',
    'POST /admin/auth/forgot-password',
    'POST /admin/auth/login',
    'POST /admin/auth/logout',
    'POST /admin/auth/reset-password',
    'GET /admin/banners',
    'POST /admin/banners',
    'PUT /admin/banners/sort',
    'PATCH /admin/banners/{banner}',
    'DELETE /admin/banners/{banner}',
    'GET /admin/brands',
    'POST /admin/brands',
    'PUT /admin/brands/sort',
    'GET /admin/brands/{brand}',
    'PATCH /admin/brands/{brand}',
    'DELETE /admin/brands/{brand}',
    'GET /admin/categories',
    'POST /admin/categories',
    'PUT /admin/categories/sort',
    'GET /admin/categories/{category}',
    'PATCH /admin/categories/{category}',
    'DELETE /admin/categories/{category}',
    'GET /admin/coupons',
    'GET /admin/coupons/code-available',
    'POST /admin/coupons',
    'GET /admin/coupons/{coupon}',
    'PATCH /admin/coupons/{coupon}',
    'DELETE /admin/coupons/{coupon}',
    'GET /admin/coupons/{coupon}/usages',
    'GET /admin/customers',
    'GET /admin/customers/{id}',
    'POST /admin/customers/{id}/block',
    'POST /admin/customers/{id}/convert-to-trader',
    'POST /admin/customers/{id}/unblock',
    'PUT /admin/customers/{id}/email',
    'GET /admin/dashboard',
    'GET /admin/districts',
    'POST /admin/districts',
    'GET /admin/districts/custom',
    'POST /admin/districts/custom/ignore',
    'DELETE /admin/districts/custom/ignore',
    'PUT /admin/districts/sort',
    'POST /admin/districts/{district}/merge',
    'PATCH /admin/districts/{district}',
    'DELETE /admin/districts/{district}',
    'GET /admin/governorates',
    'PATCH /admin/governorates/{governorate}',
    'GET /admin/me',
    'PUT /admin/me/password',
    'GET /admin/notifications',
    'POST /admin/notifications/read-all',
    'POST /admin/notifications/{id}/read',
    'GET /admin/option-types',
    'POST /admin/option-types',
    'PUT /admin/option-types/sort',
    'PATCH /admin/option-types/{optionType}',
    'DELETE /admin/option-types/{optionType}',
    'POST /admin/option-types/{optionType}/values',
    'PUT /admin/option-types/{optionType}/values/sort',
    'PATCH /admin/option-types/{optionType}/values/{value}',
    'DELETE /admin/option-types/{optionType}/values/{value}',
    'GET /admin/orders',
    'GET /admin/orders/{order}',
    'POST /admin/orders/{order}/advance',
    'POST /admin/orders/{order}/cancel',
    'POST /admin/orders/{order}/confirm',
    'POST /admin/orders/{order}/notes',
    'GET /admin/orders/{order}/receipts/{receiptId}',
    'POST /admin/orders/{order}/reject-receipt',
    'POST /admin/orders/{order}/revert',
    'POST /admin/orders/{order}/unmark-fraud',
    'GET /admin/pages',
    'GET /admin/pages/{key}',
    'PUT /admin/pages/{key}',
    'GET /admin/products',
    'POST /admin/products',
    'PATCH /admin/products/visibility',
    'PATCH /admin/products/category',
    'DELETE /admin/products',
    'GET /admin/products/{product}',
    'PATCH /admin/products/{product}',
    'DELETE /admin/products/{product}',
    'POST /admin/products/{product}/duplicate',
    'POST /admin/products/{product}/images',
    'PUT /admin/products/{product}/images/sort',
    'PATCH /admin/products/{product}/images/{image}',
    'DELETE /admin/products/{product}/images/{image}',
    'PUT /admin/products/{product}/options',
    'PUT /admin/products/{product}/variants',
    'PATCH /admin/products/{product}/visibility',
    'GET /admin/settings/announcement',
    'PUT /admin/settings/announcement',
    'GET /admin/settings/exchange-rate',
    'PUT /admin/settings/exchange-rate',
    'POST /admin/settings/exchange-rate/refresh',
    'GET /admin/settings/payments',
    'PUT /admin/settings/payments',
    'GET /admin/settings/shamcash',
    'PUT /admin/settings/shamcash',
    'GET /admin/settings/store',
    'PUT /admin/settings/store',
    'GET /admin/staff',
    'POST /admin/staff',
    'PATCH /admin/staff/{id}',
    'DELETE /admin/staff/{id}',
    'POST /admin/staff/{id}/invite-link',
    'POST /admin/staff/{id}/disable',
    'POST /admin/staff/{id}/enable',
    'POST /admin/staff/{id}/resend-invite',
    'GET /admin/traders',
    'GET /admin/traders/{id}',
    'POST /admin/traders/{id}/approve',
    'POST /admin/traders/{id}/reactivate',
    'POST /admin/traders/{id}/reject',
    'POST /admin/traders/{id}/suspend',
    'POST /admin/uploads',
    'PATCH /admin/variants/{variant}/availability',
    'POST /auth/forgot-password',
    'POST /auth/login',
    'POST /auth/logout',
    'POST /auth/register',
    'POST /auth/reset-password',
    'GET /barcode/{code}',
    'GET /brands/{slug}',
    'GET /brands/{slug}/facets',
    'GET /brands/{slug}/products',
    'GET /cart',
    'POST /cart/items',
    'PATCH /cart/items/{id}',
    'DELETE /cart/items/{id}',
    'POST /cart/merge',
    'POST /cart/preview',
    'DELETE /cart/unavailable',
    'GET /categories',
    'GET /categories/{slug}',
    'GET /categories/{slug}/facets',
    'GET /categories/{slug}/products',
    'GET /checkout/payment-info',
    'POST /checkout/quote',
    'GET /home',
    'GET /locations/governorates',
    'GET /locations/governorates/{governorate}/districts',
    'GET /me',
    'PATCH /me',
    'GET /me/addresses',
    'POST /me/addresses',
    'GET /me/addresses/{address}',
    'PATCH /me/addresses/{address}',
    'DELETE /me/addresses/{address}',
    'PUT /me/password',
    'PUT /me/email',
    'GET /me/trader',
    'POST /me/trader-application',
    'GET /orders',
    'POST /orders',
    'GET /orders/{number}',
    'POST /orders/{number}/cancel',
    'POST /orders/{number}/receipts',
    'GET /orders/{number}/receipts/{id}',
    'GET /pages/{key}',
    'GET /products',
    'GET /products/facets',
    'GET /products/{slug}',
    'GET /search',
    'GET /search/facets',
    'GET /search/suggest',
    'GET /settings/public',
    'GET /sitemap',
];

/**
 * Every "METHOD /path" under /api/v1, HEAD dropped, the signed private-file route excluded.
 *
 * @return list<string>
 */
function registeredApiRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/v1/'))
        ->reject(fn (RoutingRoute $route) => $route->uri() === 'api/v1/files/{type}/{id}')
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())
            ->reject(fn (string $method) => $method === 'HEAD')
            ->map(fn (string $method) => $method.' /'.substr($route->uri(), strlen('api/v1/'))))
        ->values()
        ->all();
}

it('registers exactly the approved routes under /api/v1', function () {
    $registered = registeredApiRoutes();

    expect(array_values(array_diff(APPROVED_ROUTES, $registered)))->toBe([], 'Missing routes')
        ->and(array_values(array_diff($registered, APPROVED_ROUTES)))->toBe([], 'Unexpected routes')
        ->and($registered)->toHaveCount(171)
        ->and(array_unique(APPROVED_ROUTES))->toHaveCount(171);
});
