<?php

use App\Jobs\RevalidateStorefront;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->withToken(User::factory()->staff()->create()->createToken('admin', ['admin'])->plainTextToken);
});

it('saves the icon of a category, clears it and audits it', function () {
    $id = $this->postJson(route('admin.categories.store'), ['name_ar' => 'شواحن', 'icon' => 'power-bank'])
        ->assertCreated()
        ->assertJsonPath('data.icon', 'power-bank')
        ->json('data.id');

    $this->patchJson(route('admin.categories.update', $id), ['icon' => null])->assertOk()->assertJsonPath('data.icon', null);

    expect(AuditLog::query()->where('action', 'category.updated')->sole())
        ->before->toBe(['icon' => 'power-bank'])
        ->after->toBe(['icon' => null]);
});

it('has no icon unless one is sent', function () {
    $this->postJson(route('admin.categories.store'), ['name_ar' => 'شواحن'])->assertCreated()->assertJsonPath('data.icon', null);
});

it('refuses an icon that is not a key', function (string $icon) {
    $this->patchJson(route('admin.categories.update', Category::factory()->create()), ['icon' => $icon])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('icon', 'details');
})->with(['Power', 'power bank', 'power_bank', '<svg>', 'شاحن', str_repeat('a', 41)]);

it('sends the icon with the category everywhere the store lists it', function () {
    $main = Category::factory()->create(['icon' => 'phone']);
    $child = Category::factory()->create(['parent_id' => $main->id, 'icon' => 'android']);
    Product::factory()->published()->create(['category_id' => $child->id]);

    $this->getJson('/api/v1/home')->assertOk()
        ->assertJsonPath('data.categories.0.icon', 'phone')
        ->assertJsonPath('data.category_sections.0.category.icon', 'phone');
    $this->getJson('/api/v1/categories')->assertOk()
        ->assertJsonPath('data.0.icon', 'phone')
        ->assertJsonPath('data.0.children.0.icon', 'android');
});

it('refreshes the home page and the category when the icon changes', function () {
    config(['smartlife.revalidate.url' => 'https://store.test/api/revalidate']);
    Queue::fake([RevalidateStorefront::class]);
    $category = Category::factory()->create();

    $this->patchJson(route('admin.categories.update', $category), ['icon' => 'phone'])->assertOk();

    Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->tags === ['home', "category:{$category->id}"]);
});
