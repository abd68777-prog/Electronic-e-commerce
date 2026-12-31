<?php

beforeEach(function () {
    config(['smartlife.storefront.key' => 'storefront-secret']);
});

it('gives the storefront server its own allowance beyond the visitor limit', function (string $path) {
    foreach (range(1, 61) as $i) {
        $this->getJson("{$path}?q=phone{$i}", ['X-Storefront-Key' => 'storefront-secret'])->assertOk();
    }

    // Its requests used none of this address's own allowance.
    $this->flushHeaders()->getJson("{$path}?q=phone")->assertOk()->assertHeader('X-RateLimit-Limit', 60)->assertHeader('X-RateLimit-Remaining', 59);
})->with(['/api/v1/search', '/api/v1/search/facets']);

it('limits the storefront server at its own allowance', function () {
    config(['smartlife.storefront.search_per_minute' => 2]);
    $this->withHeader('X-Storefront-Key', 'storefront-secret');

    $this->getJson('/api/v1/search?q=phone')->assertOk();
    $this->getJson('/api/v1/search?q=phone')->assertOk();

    $this->getJson('/api/v1/search?q=phone')->assertTooManyRequests()->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('keeps the visitor limit without the right key', function (?string $configured, ?string $sent) {
    config(['smartlife.storefront.key' => $configured]);
    if ($sent !== null) {
        $this->withHeader('X-Storefront-Key', $sent);
    }

    $this->getJson('/api/v1/search?q=phone')->assertOk()->assertHeader('X-RateLimit-Limit', 60);
})->with([
    'no key sent' => ['storefront-secret', null],
    'a wrong key' => ['storefront-secret', 'guess'],
    'an empty key when none is configured' => [null, ''],
]);

it('refuses a visitor after 60 searches in a minute', function () {
    foreach (range(1, 60) as $i) {
        $this->getJson("/api/v1/search?q=phone{$i}")->assertOk();
    }

    $this->getJson('/api/v1/search?q=phone')->assertTooManyRequests();
});

it('leaves suggestions on their own limit, key or not', function () {
    $this->getJson('/api/v1/search/suggest?q=phone', ['X-Storefront-Key' => 'storefront-secret'])
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', 120);
});
