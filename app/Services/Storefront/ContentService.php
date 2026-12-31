<?php

namespace App\Services\Storefront;

use App\Enums\PageKey;
use App\Enums\PaymentMethod;
use App\Exceptions\ApiException;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Services\AnnouncementService;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Public content: the four static pages, the public store settings and the sitemap.
 */
class ContentService
{
    public const SITEMAP_CACHE_KEY = 'sitemap';

    public const SITEMAP_CACHE_SECONDS = 3600;

    public function __construct(private readonly SettingsService $settings, private readonly AnnouncementService $announcement) {}

    /**
     * A page not stored yet comes back with its default title and no content.
     */
    public function page(string $key): Page
    {
        $pageKey = PageKey::tryFrom($key) ?? throw ApiException::make('NOT_FOUND', 404);

        if ($page = Page::query()->where('key', $pageKey->value)->first()) {
            return $page;
        }

        [$titleAr, $titleEn] = $pageKey->defaultTitles();

        return new Page(['key' => $pageKey, 'title_ar' => $titleAr, 'title_en' => $titleEn, 'content_ar' => '', 'content_en' => '']);
    }

    /**
     * A page as the store shows it: hidden and empty pages are not found (REQ13).
     */
    public function publicPage(string $key): Page
    {
        $page = $this->page($key);

        return $this->isPublic($page) ? $page : throw ApiException::make('NOT_FOUND', 404);
    }

    /**
     * The pages of the store footer, in PageKey order.
     *
     * @return list<Page>
     */
    public function publicPages(): array
    {
        $pages = Page::query()->where('is_visible', true)->get()->keyBy(fn (Page $page) => $page->key->value);

        return array_values(array_filter(
            array_map(fn (PageKey $key) => $pages->get($key->value), PageKey::cases()),
            fn (?Page $page) => $page !== null && $this->isPublic($page),
        ));
    }

    /**
     * The contact page is the store's phone or WhatsApp; the others are their Arabic text.
     */
    public function hasContent(Page $page): bool
    {
        if ($page->key !== PageKey::Contact) {
            return $page->hasContent();
        }

        $store = (array) $this->settings->get(SettingsService::STORE, []);

        return filled($store['phone'] ?? null) || filled($store['whatsapp'] ?? null);
    }

    private function isPublic(Page $page): bool
    {
        return $page->is_visible && $this->hasContent($page);
    }

    /**
     * The store's contact details and the payment methods turned on. Nothing of the ShamCash
     * account (number, name, QR) is here: it is shown only at checkout (T18).
     *
     * @return array{store: array<string, mixed>, pages: list<Page>, payment_methods: list<PaymentMethod>, announcement: ?array<string, mixed>}
     */
    public function publicSettings(): array
    {
        return [
            'store' => (array) $this->settings->get(SettingsService::STORE, []),
            'pages' => $this->publicPages(),
            'payment_methods' => $this->settings->enabledPaymentMethods(),
            'announcement' => $this->announcement->forStore(app()->getLocale()),
        ];
    }

    /**
     * The store's public URLs: visible products, categories and brands, and the static pages.
     * Cached for an hour, and forgotten on every storefront revalidation (RevalidateBuffer).
     *
     * @return array<string, list<array{slug: string, updated_at: string}>>
     */
    public function sitemap(): array
    {
        return Cache::remember(self::SITEMAP_CACHE_KEY, self::SITEMAP_CACHE_SECONDS, fn (): array => [
            'products' => $this->entries(Product::query()->visibleInStore(), 'products'),
            'categories' => $this->entries(
                Category::query()->where('is_visible', true)->where(function (Builder $level): void {
                    $level->whereNull('parent_id')->orWhereHas('parent', fn (Builder $parent) => $parent->where('is_visible', true));
                }),
                'categories',
            ),
            'brands' => $this->entries(Brand::query()->where('is_visible', true), 'brands'),
            'pages' => array_map(fn (Page $page) => ['slug' => $page->key->value, 'updated_at' => self::time($page->updated_at)], $this->publicPages()),
        ]);
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return list<array{slug: string, updated_at: string}>
     */
    private function entries(Builder $query, string $table): array
    {
        return $query->orderBy("{$table}.id")
            ->toBase()
            ->get(["{$table}.slug", "{$table}.updated_at"])
            ->map(fn (object $row) => ['slug' => $row->slug, 'updated_at' => self::time($row->updated_at)])
            ->all();
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601ZuluString();
    }
}
