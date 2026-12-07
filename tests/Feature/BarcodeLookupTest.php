<?php

use App\Enums\VariantStatus;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;

beforeEach(function () {
    $this->product = Product::factory()->create(['is_visible' => true, 'is_publishable' => true, 'slug' => 'iphone-15']);
    $this->variant = Variant::factory()->for($this->product)->create([
        'combination_key' => 'k1', 'barcode' => '6281234567890', 'retail_price' => '100.00', 'wholesale_price' => '77.77',
    ]);
});

it('leads a scanned barcode to its product and variant, without prices', function () {
    $trader = User::factory()->trader()->create();

    $response = $this->withToken($trader->createToken('store', ['store'])->plainTextToken)
        ->getJson('/api/v1/barcode/6281234567890')
        ->assertOk()
        ->assertExactJson(['data' => ['product_slug' => 'iphone-15', 'variant_id' => $this->variant->id]]);

    expect($response->getContent())->not->toContain('77.77')->not->toContain('100.00');
});

it('finds nothing the store does not sell', function (Closure $setup, string $code) {
    $setup($this);

    $this->getJson("/api/v1/barcode/{$code}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
})->with([
    'a hidden product' => [fn ($test) => $test->product->update(['is_visible' => false]), '6281234567890'],
    'an archived variant' => [fn ($test) => $test->variant->update(['status' => VariantStatus::Archived]), '6281234567890'],
    'an unpriced variant' => [fn ($test) => $test->variant->update(['retail_price' => null]), '6281234567890'],
    'an unknown barcode' => [fn () => null, '12345678'],
    'not a barcode' => [fn () => null, 'abc'],
]);

it('limits lookups to 30 a minute', function () {
    foreach (range(1, 30) as $i) {
        $this->getJson('/api/v1/barcode/12345678')->assertNotFound();
    }

    $this->getJson('/api/v1/barcode/12345678')->assertStatus(429);
});
