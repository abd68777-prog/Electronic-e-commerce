<?php

namespace App\Models;

use App\Enums\OptionDisplay;
use App\Models\Concerns\Translatable;
use Database\Factories\OptionTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OptionType extends Model
{
    /** @use HasFactory<OptionTypeFactory> */
    use HasFactory, Translatable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name_ar',
        'name_en',
        'unit',
        'unit_en',
        'unit_spaced',
        'display',
        'has_images',
        'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'display' => OptionDisplay::class,
            'sort' => 'integer',
            'unit_spaced' => 'boolean',
            'has_images' => 'boolean',
        ];
    }

    /**
     * @return HasMany<OptionValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(OptionValue::class)->chaperone('optionType')->orderBy('sort')->orderBy('id');
    }
}
