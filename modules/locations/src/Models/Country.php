<?php

namespace Smartlife\Locations\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Smartlife\Locations\Database\Factories\CountryFactory;
use Smartlife\Locations\Models\Concerns\HasLocalizedName;

/**
 * @property int $id
 * @property string $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property string $phone_code
 */
class Country extends Model
{
    /** @use HasFactory<CountryFactory> */
    use HasFactory, HasLocalizedName;

    protected $fillable = ['code', 'name_ar', 'name_en', 'phone_code'];

    /**
     * @return HasMany<Governorate, $this>
     */
    public function governorates(): HasMany
    {
        return $this->hasMany(Governorate::class);
    }

    protected static function newFactory(): CountryFactory
    {
        return CountryFactory::new();
    }
}
