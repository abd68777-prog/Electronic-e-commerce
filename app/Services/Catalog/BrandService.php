<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Exceptions\ApiException;
use App\Jobs\RecomputeBrandProducts;
use App\Models\Brand;
use App\Services\AuditLogger;
use App\Services\Storefront\RevalidateBuffer;
use App\Support\Slug;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin brands. A brand is optional on a product; a brand that products use cannot be deleted.
 */
class BrandService
{
    public function __construct(private readonly SortService $sorter, private readonly AuditLogger $audit, private readonly RevalidateBuffer $revalidate) {}

    /**
     * @return Collection<int, Brand>
     */
    public function list(): Collection
    {
        return Brand::query()->withCount('products')->orderBy('sort')->orderBy('id')->get();
    }

    public function present(Brand $brand): Brand
    {
        return $brand->loadCount('products');
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminBrandInput
     */
    public function create(array $data): Brand
    {
        $brand = new Brand($data);
        $brand->slug = $data['slug'] ?? Slug::unique('brands', [$data['name_en'] ?? null, $data['name_ar']], 'brand');
        $brand->sort = (int) Brand::query()->max('sort') + 1;

        DB::transaction(function () use ($brand): void {
            $brand->save();
            $this->audit->logCreated(AuditType::Catalog, 'brand.created', $brand);
            $this->revalidate->add("brand:{$brand->id}", 'home');
        });

        return $this->present($brand);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminBrandInput (any subset)
     */
    public function update(Brand $brand, array $data): Brand
    {
        $brand->fill($data);

        if (array_key_exists('slug', $data) && $data['slug'] === null) {
            $brand->slug = Slug::unique('brands', [$brand->name_en, $brand->name_ar], 'brand', $brand->id);
        }

        DB::transaction(function () use ($brand): void {
            $brand->save();
            $this->audit->logChanges(AuditType::Catalog, 'brand.updated', $brand);
            $this->revalidate->add("brand:{$brand->id}", 'home');

            // The brand's names are part of its products' search text.
            if ($brand->wasChanged(['name_ar', 'name_en'])) {
                RecomputeBrandProducts::dispatch($brand->id)->afterCommit();
            }
        });

        return $this->present($brand);
    }

    public function delete(Brand $brand): void
    {
        if ($brand->products()->exists()) {
            throw ApiException::make('IN_USE', 409);
        }

        DB::transaction(function () use ($brand): void {
            $brand->delete();
            $this->audit->logDeleted(AuditType::Catalog, 'brand.deleted', $brand);
            $this->revalidate->add("brand:{$brand->id}", 'home');
        });
    }

    /**
     * @param  list<int>  $ids
     */
    public function sort(array $ids): void
    {
        $this->sorter->apply(Brand::query(), $ids, AuditType::Catalog);
        $this->revalidate->add('home');
    }
}
