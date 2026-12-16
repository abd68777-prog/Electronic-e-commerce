<?php

namespace App\Models;

use App\Models\Concerns\Translatable;
use Database\Factories\OptionValueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * label_ar and label_en are the text to show: "{number}{unit}" in a type with a unit, else the name.
 * They are filled on every save, so read them (or localizedField('label')), never join a unit by hand.
 */
class OptionValue extends Model
{
    /** A value of a type with a unit: a plain number. */
    public const NUMBER_PATTERN = '/^\d{1,9}(\.\d{1,3})?$/';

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

    protected static function booted(): void
    {
        static::saving(fn (OptionValue $value) => $value->fillLabels());
    }

    public function fillLabels(): void
    {
        $type = $this->optionType;

        if ($type?->unit === null || ! $this->isNumber()) {
            $this->label_ar = $this->name_ar;
            $this->label_en = $this->name_en;

            return;
        }

        $space = $type->unit_spaced ? ' ' : '';
        $this->label_ar = $this->name_ar.$space.$type->unit;
        $this->label_en = $type->unit_en === null ? null : $this->name_ar.$space.$type->unit_en;
    }

    /**
     * A value that is not a number in a type with a unit ("1t" among GB values): the owner fixes it.
     */
    public function needsFix(): bool
    {
        return $this->optionType?->unit !== null && ! $this->isNumber();
    }

    private function isNumber(): bool
    {
        return preg_match(self::NUMBER_PATTERN, (string) $this->name_ar) === 1;
    }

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
