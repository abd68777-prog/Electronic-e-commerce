<?php

namespace App\Models;

use App\Models\Concerns\Translatable;
use Database\Factories\OptionValueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OptionValue extends Model
{
    /** @use HasFactory<OptionValueFactory> */
    use HasFactory, Translatable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'option_type_id',
        'name_ar',
        'name_en',
        'color_hex',
        'sort',
        'is_hidden',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_hidden' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<OptionType, $this>
     */
    public function optionType(): BelongsTo
    {
        return $this->belongsTo(OptionType::class);
    }
}
