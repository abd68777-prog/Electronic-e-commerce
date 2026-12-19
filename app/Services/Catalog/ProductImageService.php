<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Jobs\ProcessProductImage;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\AuditLogger;
use App\Services\Media\ProductImageFiles;
use App\Services\ProductDisplayService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Product images: upload (processed to WebP in the queue), order, link to an option value and
 * delete. Every change ends with ProductDisplayService::recompute.
 */
class ProductImageService
{
    public const MAX_IMAGES = 15;

    public function __construct(
        private readonly ProductDisplayService $display,
        private readonly SortService $sorter,
        private readonly ProductImageFiles $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Stores the originals on the private disk and queues their processing. The returned images
     * are still processing unless the queue runs synchronously.
     *
     * @param  list<UploadedFile>  $files
     * @param  list<int>  $valueIds  The combination the pictures show; none for general pictures
     * @return Collection<int, ProductImage>
     */
    public function upload(Product $product, array $files, array $valueIds): Collection
    {
        $valueIds = $this->assertValuesOfProduct($product, $valueIds);
        $stored = [];

        try {
            $images = DB::transaction(function () use ($product, $files, $valueIds, &$stored): Collection {
                Product::query()->whereKey($product->id)->lockForUpdate()->first();

                if ($product->images()->count() + count($files) > self::MAX_IMAGES) {
                    throw ValidationException::withMessages(['images' => __('media.too_many_images', ['max' => self::MAX_IMAGES])]);
                }

                $sort = (int) $product->images()->max('sort');
                $images = new Collection;

                foreach ($files as $file) {
                    $uuid = (string) Str::uuid();
                    $original = $file->storeAs("tmp/product-images/{$product->id}", $uuid.'.'.($file->guessExtension() ?? 'img'), ['disk' => 'local']);
                    $stored[] = $original;

                    $image = $product->images()->create([
                        'path_base' => "products/{$product->id}/{$uuid}",
                        'original_path' => $original,
                        'sort' => ++$sort,
                    ]);
                    $image->values()->attach($valueIds);
                    $images->push($image);
                }

                $this->audit->log(AuditType::Product, 'product.images_uploaded', $product, null, [
                    'image_ids' => $images->modelKeys(),
                    'option_value_ids' => $valueIds,
                ]);

                return $images;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($stored);

            throw $exception;
        }

        foreach ($images as $image) {
            ProcessProductImage::dispatch($image->id);
        }

        return $images->each->refresh();
    }

    /**
     * Writes the three WebP sizes of a processing image and marks it processed. An image deleted
     * meanwhile leaves nothing behind.
     */
    public function process(ProductImage $image): void
    {
        $local = Storage::disk('local');
        $original = $image->original_path;

        if ($original === null || ! $local->exists($original)) {
            return;
        }

        $size = $this->files->write($image->path_base, $local->path($original));

        $updated = ProductImage::query()->whereKey($image->id)->whereNotNull('original_path')->update([
            'width' => $size['width'],
            'height' => $size['height'],
            'original_path' => null,
        ]);

        $local->delete($original);

        if ($updated === 0) {
            $this->deleteFiles($image->path_base);

            return;
        }

        $this->display->recompute($image->product()->firstOrFail());
    }

    /**
     * @param  list<int>  $ids  Every image of the product, in the new order
     */
    public function sort(Product $product, array $ids): void
    {
        DB::transaction(function () use ($product, $ids): void {
            $this->sorter->apply(ProductImage::query()->where('product_id', $product->id), $ids, AuditType::Product, $product->id);
            $this->display->recompute($product);
        });
    }

    /**
     * @param  list<int>  $valueIds  The combination the picture shows; none for a general picture
     */
    public function setOptionValues(ProductImage $image, array $valueIds): ProductImage
    {
        $valueIds = $this->assertValuesOfProduct($image->product, $valueIds);
        $before = $image->valueIds();

        if ($before !== $valueIds) {
            DB::transaction(function () use ($image, $valueIds, $before): void {
                $image->values()->sync($valueIds);
                $this->audit->log(AuditType::Product, 'product_image.updated', $image, ['option_value_ids' => $before], ['option_value_ids' => $valueIds]);
                $this->display->recompute($image->product);
            });
        }

        return $image->load('values:id');
    }

    public function delete(ProductImage $image): void
    {
        $product = $image->product;

        DB::transaction(function () use ($image, $product): void {
            $image->delete();
            $this->audit->log(AuditType::Product, 'product_image.deleted', $image, ['product_id' => $product->id, 'option_value_ids' => $image->valueIds()]);
            $this->display->recompute($product);
        });

        $this->deleteFiles($image->path_base, $image->original_path);
    }

    public function deleteFiles(string $pathBase, ?string $originalPath = null): void
    {
        $this->files->delete($pathBase);

        if ($originalPath !== null) {
            Storage::disk('local')->delete($originalPath);
        }
    }

    /**
     * The values of a picture (REQ15): each from one of the product's option types whose pictures
     * change with it (has_images), at most one per type. 422 on option_value_ids otherwise.
     *
     * @param  list<int>  $valueIds
     * @return list<int> Sorted
     */
    private function assertValuesOfProduct(Product $product, array $valueIds): array
    {
        $valueIds = collect($valueIds)->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();

        if ($valueIds === []) {
            return [];
        }

        $values = OptionValue::query()
            ->with('optionType:id,has_images')
            ->whereKey($valueIds)
            ->whereIn('option_type_id', $product->optionTypes()->pluck('option_types.id'))
            ->get();

        $message = match (true) {
            $values->count() !== count($valueIds) => __('media.value_not_in_product'),
            $values->contains(fn (OptionValue $value) => ! $value->optionType->has_images) => __('media.type_without_images'),
            $values->pluck('option_type_id')->duplicates()->isNotEmpty() => __('media.one_value_per_option'),
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['option_value_ids' => $message]);
        }

        return $valueIds;
    }
}
