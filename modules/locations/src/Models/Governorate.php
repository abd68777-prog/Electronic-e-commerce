<?php

namespace Smartlife\Locations\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Smartlife\Locations\Database\Factories\GovernorateFactory;
use Smartlife\Locations\Models\Concerns\HasLocalizedName;

/**
 * @property int $id
 * @property int $country_id
 * @property string $name_ar
 * @property string|null $name_en
 * @property int $sort
 * @property bool $delivery_enabled
 * @property string|null $delivery_fee USD; null = not set yet, 0.00 = free
 * @property int|null $delivery_days_min
 * @property int|null $delivery_days_max
 * @property string|null $center_lat
 * @property string|null $center_lng
 */
class Governorate extends Model
{
    /** @use HasFactory<GovernorateFactory> */
    use HasFactory, HasLocalizedName;

    protected $fillable = ['country_id', 'name_ar', 'name_en', 'sort', 'delivery_enabled', 'delivery_fee', 'delivery_days_min', 'delivery_days_max', 'center_lat', 'center_lng'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'delivery_enabled' => 'boolean',
            'delivery_fee' => 'decimal:2',
            'delivery_days_min' => 'integer',
            'delivery_days_max' => 'integer',
            'center_lat' => 'decimal:7',
            'center_lng' => 'decimal:7',
        ];
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * @return HasMany<District, $this>
     */
    public function districts(): HasMany
    {
        return $this->hasMany(District::class);
    }

    /**
     * @param  Builder<Governorate>  $query
     */
    #[Scope]
    protected function deliveryEnabled(Builder $query): void
    {
        $query->where('delivery_enabled', true);
    }

    /**
     * @param  Builder<Governorate>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('id');
    }

    protected static function newFactory(): GovernorateFactory
    {
        return GovernorateFactory::new();
    }
}
