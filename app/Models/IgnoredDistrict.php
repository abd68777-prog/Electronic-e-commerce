<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A typed text the owner hid from the custom districts list.
 */
class IgnoredDistrict extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['governorate_id', 'text', 'text_key'];
}
