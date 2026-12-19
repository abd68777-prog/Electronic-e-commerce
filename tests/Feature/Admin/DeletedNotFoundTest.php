<?php

use App\Enums\AuditType;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Product;
use App\Models\User;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
    $this->owner = User::factory()->owner()->create(['name' => 'المالك']);
    $this->withToken($this->owner->createToken('admin', ['admin'])->plainTextToken);
});

it('says when and by whom a deleted product was deleted (REQ14)', function () {
    $product = Product::factory()->create();
    $this->deleteJson(route('admin.products.destroy', $product))->assertNoContent();
    $deletedAt = AuditLog::query()->where('action', 'product.deleted')->sole()->created_at->toIso8601ZuluString();

    $this->getJson(route('admin.products.show', $product->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND')
        ->assertJsonPath('details', ['deleted_at' => $deletedAt, 'deleted_by' => ['id' => $this->owner->id, 'name' => 'المالك']]);
});

it('finds a staff account whose invitation was cancelled through its findOrFail', function () {
    $staff = User::factory()->staff()->create(['password' => null]);
    $this->deleteJson(route('admin.staff.destroy', $staff->id))->assertNoContent();

    $this->patchJson(route('admin.staff.update', $staff->id), ['name' => 'سارة'])
        ->assertNotFound()
        ->assertJsonPath('details.deleted_by.id', $this->owner->id);
});

it('gives no deleted_by for a deletion by the system, and no details for an item that never existed', function () {
    $brand = Brand::factory()->create();
    $brand->delete();
    AuditLog::query()->create(['type' => AuditType::Catalog, 'action' => 'brand.deleted', 'subject_type' => 'brand', 'subject_id' => $brand->id]);

    $this->patchJson(route('admin.brands.update', $brand->id), ['name_ar' => 'س'])
        ->assertNotFound()
        ->assertJsonPath('details.deleted_by', null)
        ->assertJsonStructure(['details' => ['deleted_at']]);

    $this->getJson(route('admin.products.show', 999999))
        ->assertNotFound()
        ->assertJsonPath('details', []);
});
