<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Enums\VariantStatus;
use App\Exceptions\ApiException;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\Variant;
use App\Services\AuditLogger;
use App\Services\ProductDisplayService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A product's option types (up to two) and its variants: one per combination of the chosen
 * values. Variants are never deleted, because old orders point to them; a combination that is
 * no longer offered is archived, and comes back with the same id and prices if offered again.
 */
class VariantService
{
    public const MAX_OPTION_TYPES = 2;

    public const DEFAULT_KEY = 'default';

    public const DEFAULT_LABEL = 'الافتراضي';

    private const PRICE_FIELDS = ['retail_price', 'wholesale_price', 'compare_at_price'];

    /** A box barcode: 8 to 14 digits (EAN-8, UPC-A, EAN-13, GTIN-14), check digit not verified. */
    public const BARCODE_PATTERN = '/^\d{8,14}$/';

    public function __construct(private readonly ProductDisplayService $display, private readonly AuditLogger $audit) {}

    /**
     * Sets the product's option types and values and generates the variants from their
     * cartesian product. Changing the types themselves, or archiving a priced variant, needs
     * $confirm; otherwise CONFIRMATION_REQUIRED (409) lists the variants to archive and nothing changes.
     *
     * @param  list<array{option_type_id: int, value_ids: list<int>}>  $optionTypes  In position order
     */
    public function setOptions(Product $product, array $optionTypes, bool $confirm): Product
    {
        DB::transaction(function () use ($product, $optionTypes, $confirm): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();

            $values = $this->resolveValues($product, $optionTypes);
            $combinations = $this->combinations($values);
            $newTypeIds = array_map(fn (array $type) => (int) $type['option_type_id'], $optionTypes);

            $variants = $product->variants()->with('values')->get();
            $toArchive = $variants->where('status', VariantStatus::Active)->whereNotIn('combination_key', array_keys($combinations));
            $currentTypeIds = DB::table('product_option_types')->where('product_id', $product->id)->orderBy('position')->pluck('option_type_id')->map(fn ($id) => (int) $id)->all();
            $typesChanged = $currentTypeIds !== $newTypeIds;

            if (! $confirm && ($typesChanged || $toArchive->contains(fn (Variant $variant) => $variant->retail_price !== null))) {
                $currentPositions = array_flip($currentTypeIds);

                throw ApiException::make('CONFIRMATION_REQUIRED', 409, [
                    'variants_to_archive' => $toArchive->map(fn (Variant $variant) => [
                        'id' => $variant->id,
                        'label_ar' => self::label($variant, $currentPositions),
                    ])->values()->all(),
                ]);
            }

            [$before, $after] = $this->audit->diff([
                'option_type_ids' => $currentTypeIds,
                'variant_keys' => $variants->where('status', VariantStatus::Active)->sortBy('sort')->pluck('combination_key')->values()->all(),
            ], [
                'option_type_ids' => $newTypeIds,
                'variant_keys' => array_map('strval', array_keys($combinations)),
            ]);

            if ($after !== []) {
                $this->audit->log(AuditType::Product, 'product.options_updated', $product, $before, $after);
            }

            DB::table('product_option_types')->where('product_id', $product->id)->delete();
            foreach ($newTypeIds as $index => $typeId) {
                DB::table('product_option_types')->insert(['product_id' => $product->id, 'option_type_id' => $typeId, 'position' => $index + 1]);
            }

            $sort = 0;
            foreach ($combinations as $key => $valueIds) {
                $existing = $variants->firstWhere('combination_key', $key);

                if ($existing) {
                    $existing->forceFill(['status' => VariantStatus::Active, 'sort' => $sort])->save();
                } else {
                    $variant = $product->variants()->create([
                        'combination_key' => $key,
                        'retail_price' => null,
                        'is_available' => true,
                        'sort' => $sort,
                        'status' => VariantStatus::Active,
                    ]);
                    $variant->values()->attach($valueIds);
                }

                $sort++;
            }

            Variant::query()->whereKey($toArchive->modelKeys())->update(['status' => VariantStatus::Archived]);

            $this->display->recompute($product);
        });

        return $product;
    }

    /**
     * Saves the changed fields of several active variants of the product. Prices are checked on
     * the resulting values: compare_at above retail, wholesale not above retail.
     *
     * A barcode is never used twice, archived variants included: one held by an active variant or
     * by a variant of another product is VALIDATION_FAILED. One held by an archived variant of the
     * same product moves to the new variant (T18R decision 8). Barcodes may be swapped in one request.
     *
     * @param  list<array<string, mixed>>  $updates  Validated AdminVariantUpdate items
     */
    public function updateVariants(Product $product, array $updates): Product
    {
        $variants = $product->variants()->where('status', VariantStatus::Active)->get()->keyBy('id');
        $errors = [];

        foreach ($updates as $index => $update) {
            $variant = $variants->get($update['id']);

            if ($variant === null) {
                $errors["variants.{$index}.id"] = __('catalog.variant_not_active');

                continue;
            }

            $retail = array_key_exists('retail_price', $update) ? $update['retail_price'] : $variant->retail_price;
            $wholesale = array_key_exists('wholesale_price', $update) ? $update['wholesale_price'] : $variant->wholesale_price;
            $compareAt = array_key_exists('compare_at_price', $update) ? $update['compare_at_price'] : $variant->compare_at_price;

            if ($compareAt !== null && ($retail === null || bccomp($compareAt, $retail, 2) <= 0)) {
                $errors["variants.{$index}.compare_at_price"] = __('catalog.compare_at_above_retail');
            }

            if ($wholesale !== null && ($retail === null || bccomp($wholesale, $retail, 2) > 0)) {
                $errors["variants.{$index}.wholesale_price"] = __('catalog.wholesale_not_above_retail');
            }
        }

        $barcodeUpdates = array_filter($updates, fn (array $update) => array_key_exists('barcode', $update) && $update['barcode'] !== null);
        $releasing = array_map(fn (array $update) => $update['id'], $updates);
        $holders = Variant::query()
            ->whereIn('barcode', array_column($barcodeUpdates, 'barcode'))
            ->get(['id', 'product_id', 'barcode', 'status'])
            ->keyBy('barcode');
        $moving = [];

        foreach ($barcodeUpdates as $index => $update) {
            $holder = $holders->get($update['barcode']);

            if ($holder === null || $holder->id === $update['id']) {
                continue;
            }

            if ($holder->product_id === $product->id && $holder->status === VariantStatus::Archived) {
                $moving[] = $holder->id;
            } elseif (! in_array($holder->id, $releasing, true) || $holder->status === VariantStatus::Archived) {
                $errors["variants.{$index}.barcode"] = __('catalog.barcode_taken');
            } elseif (! $this->releasesBarcode($updates, $holder->id, $update['barcode'])) {
                $errors["variants.{$index}.barcode"] = __('catalog.barcode_taken');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($product, $variants, $updates, $moving): void {
            // Free the moved and the changed barcodes first, so a swap does not hit the unique index.
            $changing = array_map(fn (array $update) => $update['id'], array_filter($updates, fn (array $update) => array_key_exists('barcode', $update)));
            Variant::query()->whereKey([...$moving, ...$changing])->whereNotNull('barcode')->update(['barcode' => null]);

            foreach ($updates as $update) {
                $variant = $variants->get($update['id']);
                $variant->fill(array_intersect_key($update, array_flip([...self::PRICE_FIELDS, 'is_available', 'stock_qty', 'sort', 'barcode'])));

                // A tracked stock that changes sets the availability (none left: not available,
                // some: available again), unless the same update says otherwise (REQ11).
                if ($variant->isDirty('stock_qty') && $variant->stock_qty !== null && ! array_key_exists('is_available', $update)) {
                    $variant->is_available = $variant->stock_qty > 0;
                }

                $variant->save();

                // One change of prices and other fields is two rows: price, and product for the rest.
                $this->audit->logChanges(AuditType::Price, 'price.updated', $variant, self::PRICE_FIELDS);
                $this->audit->logChanges(AuditType::Product, 'variant.updated', $variant, null, self::PRICE_FIELDS);
            }

            $this->display->recompute($product);
        });

        return $product;
    }

    /**
     * Whether the request gives the variant holding $barcode another barcode (or none).
     *
     * @param  list<array<string, mixed>>  $updates
     */
    private function releasesBarcode(array $updates, int $variantId, string $barcode): bool
    {
        foreach ($updates as $update) {
            if ($update['id'] === $variantId && array_key_exists('barcode', $update)) {
                return $update['barcode'] !== $barcode;
            }
        }

        return false;
    }

    public function setAvailability(Variant $variant, bool $available): Variant
    {
        DB::transaction(function () use ($variant, $available): void {
            $variant->forceFill(['is_available' => $available])->save();
            $this->audit->logChanges(AuditType::Product, 'variant.availability_changed', $variant, ['is_available']);
            $this->display->recompute($variant->product);
        });

        return $variant;
    }

    /**
     * The variant's value names in the order of their type's position on the product,
     * e.g. «أسود / 128GB»; «الافتراضي» for the variant of a product without options.
     *
     * @param  array<int, int>  $positions  option_type_id => position
     */
    public static function label(Variant $variant, array $positions): string
    {
        if ($variant->values->isEmpty()) {
            return self::DEFAULT_LABEL;
        }

        return $variant->values
            ->sortBy(fn (OptionValue $value) => [$positions[$value->option_type_id] ?? PHP_INT_MAX, $value->option_type_id])
            ->pluck('label_ar')
            ->implode(' / ');
    }

    /**
     * Checks that each value belongs to its type and that hidden values are not newly added
     * (a hidden value already used by the product may stay). Returns the value ids per type.
     *
     * @param  list<array{option_type_id: int, value_ids: list<int>}>  $optionTypes
     * @return list<list<int>>
     */
    private function resolveValues(Product $product, array $optionTypes): array
    {
        $usedValueIds = DB::table('variant_values')
            ->join('variants', 'variants.id', '=', 'variant_values.variant_id')
            ->where('variants.product_id', $product->id)
            ->pluck('variant_values.option_value_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $errors = [];
        $resolved = [];

        foreach ($optionTypes as $index => $type) {
            $valueIds = array_map('intval', $type['value_ids']);
            $found = OptionValue::query()->where('option_type_id', $type['option_type_id'])->whereKey($valueIds)->get();

            if ($found->count() !== count($valueIds)) {
                $errors["option_types.{$index}.value_ids"] = __('catalog.value_not_in_type');
            } elseif ($found->contains(fn (OptionValue $value) => $value->is_hidden && ! in_array($value->id, $usedValueIds, true))) {
                $errors["option_types.{$index}.value_ids"] = __('catalog.value_hidden');
            }

            $resolved[] = $valueIds;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $resolved;
    }

    /**
     * The cartesian product of the values, in position order, keyed by combination_key
     * (value ids ascending, joined by "-"; "default" when there are no options).
     *
     * @param  list<list<int>>  $values
     * @return array<string, list<int>>
     */
    private function combinations(array $values): array
    {
        $tuples = [[]];

        foreach ($values as $valueIds) {
            $tuples = Collection::make($tuples)
                ->flatMap(fn (array $tuple) => array_map(fn (int $id) => [...$tuple, $id], $valueIds))
                ->all();
        }

        $combinations = [];

        foreach ($tuples as $tuple) {
            $sorted = $tuple;
            sort($sorted);
            $combinations[$sorted === [] ? self::DEFAULT_KEY : implode('-', $sorted)] = $tuple;
        }

        return $combinations;
    }
}
