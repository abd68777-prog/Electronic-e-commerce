<?php

namespace App\Models;

use App\Enums\BannerLinkType;
use Database\Factories\BannerFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    /** @use HasFactory<BannerFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'image_desktop_ar',
        'image_mobile_ar',
        'image_desktop_en',
        'image_mobile_en',
        'alt_ar',
        'alt_en',
        'link_type',
        'link_target',
        'sort',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'link_type' => BannerLinkType::class,
            'sort' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * Active and inside its dates (either may be open).
     *
     * @param  Builder<Banner>  $query
     */
    #[Scope]
    protected function showing(Builder $query): void
    {
        $query->where('is_active', true)
            ->where(fn (Builder $start) => $start->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }
}
