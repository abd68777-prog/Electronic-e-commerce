<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Enums\OptionDisplay;
use App\Exceptions\ApiException;
use App\Jobs\RecomputeOptionValueProducts;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Services\AuditLogger;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Option types (color, capacity…) and their values, shared by all products: "Black" is one value
 * for every black product. A value used by a variant or a product image cannot be deleted; it is
 * hidden instead, so it is no longer offered for new combinations.
 */
class OptionCatalogService
{
    private const LABELS = ['label_ar', 'label_en'];

    public function __construct(private readonly SortService $sorter, private readonly AuditLogger $audit, private readonly RevalidateBuffer $revalidate) {}

    /**
     * @return Collection<int, OptionType>
     */
    public function list(): Collection
    {
        return $this->withTypeProductsCount(OptionType::query())
            ->with(['values' => fn ($query) => $this->withProductsCount($query)])
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
    }

    public function presentType(OptionType $type): OptionType
    {
        return $this->withTypeProductsCount(OptionType::query())
            ->with(['values' => fn ($query) => $this->withProductsCount($query)])
            ->findOrFail($type->id);
    }

    public function presentValue(OptionValue $value): OptionValue
    {
        return $this->withProductsCount(OptionValue::query())->with('optionType')->findOrFail($value->id);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminOptionTypeInput
     */
    public function createType(array $data): OptionType
    {
        $type = DB::transaction(function () use ($data): OptionType {
            $display = OptionDisplay::from($data['display'] ?? OptionDisplay::Button->value);
            $type = OptionType::create([
                'display' => $display,
                'has_images' => $display === OptionDisplay::Swatch,
                ...$this->withUnit($data),
                'sort' => (int) OptionType::query()->max('sort') + 1,
            ]);
            $this->audit->logCreated(AuditType::Catalog, 'option_type.created', $type);

            return $type;
        });

        return $this->presentType($type);
    }

    /**
     * A type switched to swatch needs a color on every value (VALIDATION_FAILED on `display`).
     * has_images cannot be turned off while pictures are linked to its values (409 IN_USE with
     * images_count): unlink them first, so the store's pictures never change unseen.
     * Changing the unit rewrites the labels of its values (see applyUnit).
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

        if (array_key_exists('has_images', $data) && ! $data['has_images'] && $type->has_images) {
            $linked = DB::table('product_image_values')
                ->join('option_values', 'option_values.id', '=', 'product_image_values.option_value_id')
                ->where('option_values.option_type_id', $type->id)
                ->distinct()
                ->count('product_image_values.product_image_id');

            if ($linked > 0) {
                throw ApiException::make('IN_USE', 409, ['images_count' => $linked]);
            }
        }

        DB::transaction(function () use ($type, $data): void {
            $hadUnit = $type->unit !== null;
            $type->update($this->withUnit($data, $type));
            $this->audit->logChanges(AuditType::Catalog, 'option_type.updated', $type);

            if ($type->wasChanged(['unit', 'unit_en', 'unit_spaced'])) {
                $this->applyUnit($type, $hadUnit);
            }

            // The product page shows how the type is drawn and whether its pictures follow it.
            if ($type->wasChanged(['display', 'has_images'])) {
                $this->revalidate->productPages(DB::table('product_option_types')->where('option_type_id', $type->id)->pluck('product_id')->map(fn ($id): int => (int) $id)->all());
            }
        });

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
            $this->audit->logDeleted(AuditType::Catalog, 'option_type.deleted', $type);
        });
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminOptionValueInput
     */
    public function createValue(OptionType $type, array $data): OptionValue
    {
        $value = DB::transaction(function () use ($type, $data): OptionValue {
            $value = $type->values()->create([
                ...$this->valueData($type, $data),
                'sort' => (int) OptionValue::query()->where('option_type_id', $type->id)->max('sort') + 1,
            ]);
            $this->audit->logCreated(AuditType::Catalog, 'option_value.created', $value, self::LABELS);

            return $value;
        });

        return $this->presentValue($value);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminOptionValueInput (any subset)
     */
    public function updateValue(OptionValue $value, array $data): OptionValue
    {
        DB::transaction(function () use ($value, $data): void {
            $value->update($this->valueData($value->optionType, $data, $value));
            $this->audit->logChanges(AuditType::Catalog, 'option_value.updated', $value, null, self::LABELS);

            // Value names are part of the search text of the products that use them.
            if ($value->wasChanged(self::LABELS)) {
                RecomputeOptionValueProducts::dispatch($value->id)->afterCommit();
            }
        });

        return $this->presentValue($value);
    }

    public function deleteValue(OptionValue $value): void
    {
        if ($this->isValueUsed($value->id)) {
            throw ApiException::make('IN_USE', 409);
        }

        DB::transaction(function () use ($value): void {
            $value->delete();
            $this->audit->logDeleted(AuditType::Catalog, 'option_value.deleted', $value, self::LABELS);
        });
    }

    /**
     * @param  list<int>  $ids
     */
    public function sortTypes(array $ids): void
    {
        $this->sorter->apply(OptionType::query(), $ids, AuditType::Catalog);
    }

    /**
     * @param  list<int>  $ids
     */
    public function sortValues(OptionType $type, array $ids): void
    {
        $this->sorter->apply(OptionValue::query()->where('option_type_id', $type->id), $ids, AuditType::Catalog, $type->id);
    }

    /**
     * Without a unit, its English form and spacing mean nothing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withUnit(array $data, ?OptionType $type = null): array
    {
        $unit = array_key_exists('unit', $data) ? $data['unit'] : $type?->unit;

        return $unit === null ? [...$data, 'unit' => null, 'unit_en' => null, 'unit_spaced' => false] : $data;
    }

    /**
     * A number reads the same in both languages, so it has no English name.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function valueData(OptionType $type, array $data, ?OptionValue $value = null): array
    {
        $isNumber = preg_match(OptionValue::NUMBER_PATTERN, (string) ($data['name_ar'] ?? $value?->name_ar)) === 1;

        return $type->unit !== null && $isNumber ? [...$data, 'name_en' => null] : $data;
    }

    /**
     * Saves the values again after a unit change. A new unit turns "128GB" into the number 128 when
     * the label stays the same; removing the unit puts it back in the names.
     */
    private function applyUnit(OptionType $type, bool $hadUnit): void
    {
        foreach ($type->values()->get() as $value) {
            $value->setRelation('optionType', $type);

            if ($type->unit === null) {
                $value->fill(['name_ar' => $value->label_ar, 'name_en' => $value->label_en]);
            } elseif (! $hadUnit) {
                $this->stripUnit($value, $type);
            }

            $value->save();

            if ($value->wasChanged(self::LABELS)) {
                RecomputeOptionValueProducts::dispatch($value->id)->afterCommit();
            }
        }
    }

    private function stripUnit(OptionValue $value, OptionType $type): void
    {
        $number = trim(Str::beforeLast($value->name_ar, $type->unit));
        $taken = OptionValue::query()->where('option_type_id', $type->id)->whereKeyNot($value->id)->where('name_ar', $number)->exists();

        if (str_ends_with($value->name_ar, $type->unit) && preg_match(OptionValue::NUMBER_PATTERN, $number) === 1 && ! $taken) {
            $value->fill(['name_ar' => $number, 'name_en' => null]);
        }
    }

    private function isValueUsed(int $valueId): bool
    {
        return DB::table('variant_values')->where('option_value_id', $valueId)->exists()
            || DB::table('product_image_values')->where('option_value_id', $valueId)->exists();
    }

    /**
     * Adds products_count: the number of distinct products with a variant using any value of the type.
     *
     * @param  Builder<OptionType>  $query
     * @return Builder<OptionType>
     */
    private function withTypeProductsCount(Builder $query): Builder
    {
        return $query->select('option_types.*')->addSelect([
            'products_count' => DB::table('variant_values')
                ->join('variants', 'variants.id', '=', 'variant_values.variant_id')
                ->join('option_values', 'option_values.id', '=', 'variant_values.option_value_id')
                ->whereColumn('option_values.option_type_id', 'option_types.id')
                ->selectRaw('count(distinct variants.product_id)'),
        ]);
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
