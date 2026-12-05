<?php

namespace App\Models\Concerns;

/**
 * For models with *_ar / *_en columns: localized('name') returns name_en when the
 * locale is en and it is not empty, otherwise name_ar.
 */
trait Translatable
{
    public function localized(string $field): ?string
    {
        $en = $this->getAttribute($field.'_en');

        if (app()->getLocale() === 'en' && $en !== null && $en !== '') {
            return $en;
        }

        return $this->getAttribute($field.'_ar');
    }
}
