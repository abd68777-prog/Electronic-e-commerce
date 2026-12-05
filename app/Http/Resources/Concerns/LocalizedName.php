<?php

namespace App\Http\Resources\Concerns;

/**
 * For store Resources: picks the field in the request language, falling back to Arabic.
 * Admin Resources return name_ar and name_en directly instead.
 */
trait LocalizedName
{
    protected function localized(?string $ar, ?string $en): ?string
    {
        if (app()->getLocale() === 'en' && $en !== null && $en !== '') {
            return $en;
        }

        return $ar;
    }

    /**
     * Reads "{$field}_ar" / "{$field}_en" from the wrapped model.
     */
    protected function localizedField(string $field = 'name'): ?string
    {
        return $this->localized($this->resource->{$field.'_ar'} ?? null, $this->resource->{$field.'_en'} ?? null);
    }
}
