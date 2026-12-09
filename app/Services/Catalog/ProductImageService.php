<?php

namespace App\Services\Catalog;

use App\Enums\AuditType;
use App\Jobs\ProcessProductImage;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\AuditLogger;
use App\Services\Media\ImageProcessor;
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

    /** Widths of {path_base}-{size}.webp on the public disk. */
    public const SIZES = ['lg' => 1600, 'md' => 800, 'sm' => 320];

    public function __construct(
        private readonly ProductDisplayService $display,
        private readonly SortService $sorter,
        private readonly ImageProcessor $processor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Stores the originals on the private disk and queues their processing. The returned images
     * are still processing unless the queue runs synchronously.
     *
     * @param  list<UploadedFile>  $files
     * @return Collection<int, ProductImage>
     */
    public function upload(Product $product, array $files, ?int $optionValueId): Collection
    {
        $this->assertValueOfProduct($product, $optionValueId);
        $stored = [];

        try {
            $images = DB::transaction(function () use ($product, $files, $optionValueId, &$stored): Collection {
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

                    $images->push($product->images()->create([
                        'option_value_id' => $optionValueId,
                        'path_base' => "products/{$product->id}/{$uuid}",
                        'original_path' => $original,
                        'sort' => ++$sort,
                    ]));
                }

                $this->audit->log(AuditType::Product, 'product.images_uploaded', $product, null, [
                    'image_ids' => $images->modelKeys(),
                    'option_value_id' => $optionValueId,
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

        $results = $this->processor->toWebp($local->path($original), self::SIZES);

        foreach ($results as $size => $result) {
            Storage::disk('public')->put("{$image->path_base}-{$size}.webp", $result['contents']);
        }

        $updated = ProductImage::query()->whereKey($image->id)->whereNotNull('original_path')->update([
            'width' => $results['lg']['width'],
            'height' => $results['lg']['height'],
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

    public function setOptionValue(ProductImage $image, ?int $optionValueId): ProductImage
    {
        $this->assertValueOfProduct($image->product, $optionValueId);

        DB::transaction(function () use ($image, $optionValueId): void {
            $image->update(['option_value_id' => $optionValueId]);
            $this->audit->logChanges(AuditType::Product, 'product_image.updated', $image, ['option_value_id']);
            $this->display->recompute($image->product);
        });

        return $image;
    }

    public function delete(ProductImage $image): void
    {
        $product = $image->product;

        DB::transaction(function () use ($image, $product): void {
            $image->delete();
            $this->audit->log(AuditType::Product, 'product_image.deleted', $image, ['product_id' => $product->id, 'option_value_id' => $image->option_value_id]);
            $this->display->recompute($product);
        });

        $this->deleteFiles($image->path_base, $image->original_path);
    }

    public function deleteFiles(string $pathBase, ?string $originalPath = null): void
    {
        Storage::disk('public')->delete(array_map(fn (string $size) => "{$pathBase}-{$size}.webp", array_keys(self::SIZES)));

        if ($originalPath !== null) {
            Storage::disk('local')->delete($originalPath);
        }
    }

    /**
     * A linked value must belong to one of the product's option types.
     */
    private function assertValueOfProduct(Product $product, ?int $optionValueId): void
    {
        if ($optionValueId === null) {
            return;
        }

        $belongs = OptionValue::query()
            ->whereKey($optionValueId)
            ->whereIn('option_type_id', $product->optionTypes()->pluck('option_types.id'))
            ->exists();

        if (! $belongs) {
            throw ValidationException::withMessages(['option_value_id' => __('media.value_not_in_product')]);
        }
    }
}
