<?php

namespace App\Services\Catalog;

use App\Enums\OptionDisplay;
use App\Exceptions\ApiException;
use App\Jobs\RecomputeOptionValueProducts;
use App\Models\OptionType;
use App\Models\OptionValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Option types (color, capacity…) and their values, shared by all products: "Black" is one value
 * for every black product. A value used by a variant or a product image cannot be deleted; it is
 * hidden instead, so it is no longer offered for new combinations.
 */
class OptionCatalogService
{
    public function __construct(private readonly SortService $sorter) {}

    /**
     * @return Collection<int, OptionType>
     */
    public function list(): Collection
    {
        return OptionType::query()
            ->with(['values' => fn ($query) => $this->withProductsCount($query)])
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
    }

    public function presentType(OptionType $type): OptionType
    {
        return $type->load(['values' => fn ($query) => $this->withProductsCount($query)]);
    }

    public function presentValue(OptionValue $value): OptionValue
    {
        return $this->withProductsCount(OptionValue::query())->findOrFail($value->id);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminOptionTypeInput
     */
    public function createType(array $data): OptionType
    {
        $type = OptionType::create([
            'display' => OptionDisplay::Button,
            ...$data,
            'sort' => (int) OptionType::query()->max('sort') + 1,
        ]);

        return $this->presentType($type);
    }

    /**
     * A type switched to swatch needs a color on every value (VALIDATION_FAILED on `display`).
     *
     * @param  array<string, mixed>  $data  Validated AdminOptionTypeInput (any subset)
     */
    public function updateType(OptionType $type, array $data): OptionType
    {
        if (($data['display'] ?? null) === OptionDisplay::Swatch->value
            && $type->display !== OptionDisplay::Swatch
            && $type->values()->whereNull('color_hex')->exists()) {
            throw ValidationException::withMessages(['display' => __('catalog.swatch_needs_colors')]);
        }

        $type->update($data);

        return $this->presentType($type);
    }

    public function deleteType(OptionType $type): void
    {
        $usedByProduct = DB::table('product_option_types')->where('option_type_id', $type->id)->exists();
        $valueIds = $type->values()->pluck('id');

        if ($usedByProduct || $valueIds->contains(fn (int $id) => $this->isValueUsed($id))) {
            throw ApiException::make('IN_USE', 409);
        }

        DB::transaction(function () use ($type): void {
            OptionValue::query()->where('option_type_id', $type->id)->delete();
            $type->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminOptionValueInput
     */
    public function createValue(OptionType $type, array $data): OptionValue
    {
        $value = $type->values()->create([
            ...$data,
            'sort' => (int) OptionValue::query()->where('option_type_id', $type->id)->max('sort') + 1,
        ]);

        return $this->presentValue($value);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminOptionValueInput (any subset)
     */
    public function updateValue(OptionValue $value, array $data): OptionValue
    {
        $value->update($data);

        // Value names are part of the search text of the products that use them.
        if ($value->wasChanged(['name_ar', 'name_en'])) {
            RecomputeOptionValueProducts::dispatch($value->id)->afterCommit();
        }

        return $this->presentValue($value);
    }

    public function deleteValue(OptionValue $value): void
    {
        if ($this->isValueUsed($value->id)) {
            throw ApiException::make('IN_USE', 409);
        }

        $value->delete();
    }

    /**
     * @param  list<int>  $ids
     */
    public function sortTypes(array $ids): void
    {
        $this->sorter->apply(OptionType::query(), $ids);
    }

    /**
     * @param  list<int>  $ids
     */
    public function sortValues(OptionType $type, array $ids): void
    {
        $this->sorter->apply(OptionValue::query()->where('option_type_id', $type->id), $ids);
    }

    private function isValueUsed(int $valueId): bool
    {
        return DB::table('variant_values')->where('option_value_id', $valueId)->exists()
            || DB::table('product_images')->where('option_value_id', $valueId)->exists();
    }

    /**
     * Adds products_count: the number of distinct products with a variant using the value.
     *
     * @template TBuilder of Builder<OptionValue>|\Illuminate\Database\Eloquent\Relations\HasMany<OptionValue, OptionType>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    private function withProductsCount($query)
    {
        return $query->select('option_values.*')->addSelect([
            'products_count' => DB::table('variant_values')
                ->join('variants', 'variants.id', '=', 'variant_values.variant_id')
                ->whereColumn('variant_values.option_value_id', 'option_values.id')
                ->selectRaw('count(distinct variants.product_id)'),
        ]);
    }
}
