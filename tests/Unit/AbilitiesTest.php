<?php

use App\Auth\Abilities;
use App\Enums\UserType;
use App\Models\User;

it('gives the owner all sixteen abilities and staff the six of the matrix', function () {
    $owner = new User(['type' => UserType::Owner]);
    $staff = new User(['type' => UserType::Staff]);

    expect(Abilities::for($owner))->toBe([
        'orders.manage', 'orders.revert', 'dashboard.sales', 'products.manage', 'prices.manage', 'catalog.manage',
        'catalog.delete', 'customers.view', 'customers.block', 'traders.manage', 'coupons.manage', 'locations.manage',
        'content.manage', 'settings.manage', 'staff.manage', 'audit.view',
    ])->and(Abilities::for($staff))->toBe([
        'orders.manage', 'products.manage', 'catalog.manage', 'customers.view', 'locations.manage', 'content.manage',
    ]);
});

it('gives store accounts no admin ability', function (UserType $type) {
    expect(Abilities::for(new User(['type' => $type])))->toBe([]);
})->with([UserType::Customer, UserType::Trader]);
