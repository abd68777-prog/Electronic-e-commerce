<?php

namespace Smartlife\Locations\Models\Concerns;

/**
 * name_en when the app locale is en and it is not empty, otherwise name_ar.
 * Kept inside the module so it does not depend on the host application.
 */
trait HasLocalizedName
{
    public function localizedName(): string
    {
        $english = $this->getAttribute('name_en');

        if (app()->getLocale() === 'en' && $english !== null && $english !== '') {
            return $english;
        }

        return (string) $this->getAttribute('name_ar');
    }
}
