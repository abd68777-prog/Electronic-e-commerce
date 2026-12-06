<?php

namespace App\Models;

use App\Enums\PageKey;
use App\Models\Concerns\Translatable;
use Database\Factories\PageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    /** @use HasFactory<PageFactory> */
    use HasFactory, Translatable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'title_ar',
        'title_en',
        'content_ar',
        'content_en',
        'seo_title_ar',
        'seo_title_en',
        'seo_desc_ar',
        'seo_desc_en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'key' => PageKey::class,
        ];
    }
}
