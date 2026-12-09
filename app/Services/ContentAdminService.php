<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\BannerLinkType;
use App\Enums\PageKey;
use App\Models\Banner;
use App\Models\Page;
use App\Services\Catalog\SortService;
use App\Services\Media\MediaStore;
use App\Services\Storefront\ContentService;
use App\Services\Storefront\RevalidateBuffer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Banners and the static pages in the panel. A banner's images are uploads (purpose banner); an
 * image no banner uses any more is deleted from the disk. Page HTML is sanitized before saving.
 */
class ContentAdminService
{
    private const IMAGE_FIELDS = ['image_desktop_ar', 'image_mobile_ar', 'image_desktop_en', 'image_mobile_en'];

    public function __construct(
        private readonly SortService $sorter,
        private readonly HtmlSanitizer $sanitizer,
        private readonly ContentService $content,
        private readonly AuditLogger $audit,
        private readonly MediaStore $store,
        private readonly RevalidateBuffer $revalidate,
    ) {}

    /**
     * @return Collection<int, Banner>
     */
    public function banners(): Collection
    {
        return Banner::query()->orderBy('sort')->orderBy('id')->get();
    }

    /**
     * A new banner goes last.
     *
     * @param  array<string, mixed>  $data  Validated AdminBannerInput
     */
    public function createBanner(array $data): Banner
    {
        $banner = DB::transaction(function () use ($data): Banner {
            $banner = Banner::query()->create([
                'link_type' => BannerLinkType::None,
                'is_active' => true,
                ...$this->withLink($data, BannerLinkType::tryFrom((string) ($data['link_type'] ?? '')) ?? BannerLinkType::None),
                'sort' => (int) Banner::query()->max('sort') + 1,
            ]);
            $this->audit->logCreated(AuditType::Content, 'banner.created', $banner);
            $this->revalidate->add('home');

            return $banner;
        });

        return $banner->refresh();
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminBannerInput (any subset)
     */
    public function updateBanner(Banner $banner, array $data): Banner
    {
        $type = isset($data['link_type']) ? BannerLinkType::from($data['link_type']) : $banner->link_type;
        $replaced = [];

        DB::transaction(function () use ($banner, $data, $type, &$replaced): void {
            $banner->fill($this->withLink($data, $type));
            $replaced = array_values(array_filter(array_map(
                fn (string $field) => $banner->isDirty($field) ? $banner->getOriginal($field) : null,
                self::IMAGE_FIELDS,
            )));
            $banner->save();
            $this->audit->logChanges(AuditType::Content, 'banner.updated', $banner);
            $this->revalidate->add('home');
        });

        $this->deleteUnusedImages($replaced);

        return $banner->refresh();
    }

    public function deleteBanner(Banner $banner): void
    {
        $images = array_values(array_filter($banner->only(self::IMAGE_FIELDS)));
        DB::transaction(function () use ($banner): void {
            $banner->delete();
            $this->audit->logDeleted(AuditType::Content, 'banner.deleted', $banner);
            $this->revalidate->add('home');
        });

        $this->deleteUnusedImages($images);
    }

    /**
     * @param  list<int>  $ids
     */
    public function sortBanners(array $ids): void
    {
        $this->sorter->apply(Banner::query(), $ids, AuditType::Content);
        $this->revalidate->add('home');
    }

    /**
     * The four pages in PageKey order; one not stored yet has its default title and no content.
     *
     * @return list<Page>
     */
    public function pages(): array
    {
        return array_map(fn (PageKey $key) => $this->content->page($key->value), PageKey::cases());
    }

    public function page(PageKey $key): Page
    {
        return $this->content->page($key->value);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AdminPageInput
     */
    public function savePage(PageKey $key, array $data): Page
    {
        $page = DB::transaction(function () use ($key, $data): Page {
            $page = Page::query()->updateOrCreate(['key' => $key->value], [
                ...$data,
                'content_ar' => (string) $this->sanitizer->clean($data['content_ar']),
                'content_en' => $this->sanitizer->clean($data['content_en'] ?? null),
            ]);

            $page->wasRecentlyCreated
                ? $this->audit->logCreated(AuditType::Content, 'page.updated', $page)
                : $this->audit->logChanges(AuditType::Content, 'page.updated', $page);

            $this->revalidate->add("page:{$key->value}");

            return $page;
        });

        return $page->refresh();
    }

    /**
     * The link target only means something for its type: none clears it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withLink(array $data, BannerLinkType $type): array
    {
        if ($type === BannerLinkType::None) {
            $data['link_target'] = null;
        } elseif (array_key_exists('link_target', $data) && $data['link_target'] !== null) {
            $data['link_target'] = (string) $data['link_target'];
        }

        return $data;
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteUnusedImages(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            $used = Banner::query()->where(function ($query) use ($path): void {
                foreach (self::IMAGE_FIELDS as $field) {
                    $query->orWhere($field, $path);
                }
            })->exists();

            if (! $used) {
                $this->store->delete([$path]);
            }
        }
    }
}
