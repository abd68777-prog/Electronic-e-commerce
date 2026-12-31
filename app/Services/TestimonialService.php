<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Models\Testimonial;
use App\Services\Catalog\SortService;
use App\Services\Media\MediaStore;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer reviews (REQ20): the owner adds them in the panel and the home page shows them. A picture
 * is an upload (purpose testimonial), deleted once no review uses it.
 */
class TestimonialService
{
    /** The most reviews the home page shows. */
    public const HOME_LIMIT = 20;

    public function __construct(
        private readonly SortService $sorter,
        private readonly AuditLogger $audit,
        private readonly MediaStore $store,
        private readonly RevalidateBuffer $revalidate,
    ) {}

    /**
     * @return Collection<int, Testimonial>
     */
    public function all(): Collection
    {
        return Testimonial::query()->orderBy('sort')->orderBy('id')->get();
    }

    /**
     * @return Collection<int, Testimonial>
     */
    public function forHome(): Collection
    {
        return Testimonial::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->limit(self::HOME_LIMIT)->get();
    }

    /**
     * A new review goes first.
     *
     * @param  array<string, mixed>  $data  Validated AdminTestimonialInput
     */
    public function create(array $data): Testimonial
    {
        return DB::transaction(function () use ($data): Testimonial {
            Testimonial::query()->toBase()->increment('sort');
            $testimonial = Testimonial::query()->create(['is_active' => true, ...$data, 'sort' => 0]);
            $this->audit->logCreated(AuditType::Content, 'testimonial.created', $testimonial);
            $this->revalidate->add('home');

            return $testimonial->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminTestimonialInput (any subset)
     */
    public function update(Testimonial $testimonial, array $data): Testimonial
    {
        $oldImage = $testimonial->image_path;

        DB::transaction(function () use ($testimonial, $data): void {
            $testimonial->update($data);
            $this->audit->logChanges(AuditType::Content, 'testimonial.updated', $testimonial);
            $this->revalidate->add('home');
        });

        if ($oldImage !== $testimonial->image_path) {
            $this->deleteUnusedImage($oldImage);
        }

        return $testimonial->refresh();
    }

    public function delete(Testimonial $testimonial): void
    {
        DB::transaction(function () use ($testimonial): void {
            $testimonial->delete();
            $this->audit->logDeleted(AuditType::Content, 'testimonial.deleted', $testimonial);
            $this->revalidate->add('home');
        });

        $this->deleteUnusedImage($testimonial->image_path);
    }

    /**
     * @param  list<int>  $ids
     */
    public function sort(array $ids): void
    {
        $this->sorter->apply(Testimonial::query(), $ids, AuditType::Content);
        $this->revalidate->add('home');
    }

    private function deleteUnusedImage(?string $path): void
    {
        if ($path !== null && ! Testimonial::query()->where('image_path', $path)->exists()) {
            $this->store->delete([$path]);
        }
    }
}
