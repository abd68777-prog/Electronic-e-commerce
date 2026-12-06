<?php

namespace App\Models;

use App\Enums\BannerLinkType;
use Database\Factories\BannerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    /** @use HasFactory<BannerFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'image_desktop_ar',
        'image_mobile_ar',
        'image_desktop_en',
        'image_mobile_en',
        'link_type',
        'link_target',
        'sort',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'link_type' => BannerLinkType::class,
            'sort' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
