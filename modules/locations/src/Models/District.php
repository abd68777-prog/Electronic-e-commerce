<?php

namespace Smartlife\Locations\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Smartlife\Locations\Database\Factories\DistrictFactory;
use Smartlife\Locations\Models\Concerns\HasLocalizedName;

/**
 * @property int $id
 * @property int $governorate_id
 * @property string $name_ar
 * @property string|null $name_en
 * @property int $sort
 * @property bool $is_visible
 */
class District extends Model
{
    /** @use HasFactory<DistrictFactory> */
    use HasFactory, HasLocalizedName;

    protected $fillable = ['governorate_id', 'name_ar', 'name_en', 'sort', 'is_visible'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_visible' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Governorate, $this>
     */
    public function governorate(): BelongsTo
    {
        return $this->belongsTo(Governorate::class);
    }

    /**
     * @param  Builder<District>  $query
     */
    #[Scope]
    protected function visible(Builder $query): void
    {
        $query->where('is_visible', true);
    }

    /**
     * @param  Builder<District>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('id');
    }

    protected static function newFactory(): DistrictFactory
    {
        return DistrictFactory::new();
    }
}
