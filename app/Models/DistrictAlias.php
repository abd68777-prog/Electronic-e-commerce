<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A text customers type for an official district, e.g. «مزة» for «المزة».
 */
class DistrictAlias extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['district_id', 'governorate_id', 'text', 'text_key'];
}
