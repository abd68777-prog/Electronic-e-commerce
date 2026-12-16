<?php

namespace App\Models;

use App\Enums\PageKey;
use App\Models\Concerns\Translatable;
use Database\Factories\PageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Page extends Model
{
    /** @use HasFactory<PageFactory> */
    use HasFactory, Translatable;

    /** @var array<string, bool> The column defaults, for a page not stored yet. */
    protected $attributes = ['is_visible' => false, 'show_updated_at' => true];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'title_ar',
        'title_en',
        'content_ar',
        'content_en',
        'image_path',
        'is_visible',
        'show_updated_at',
        'auto_shown_at',
        'updated_by',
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
            'is_visible' => 'boolean',
            'show_updated_at' => 'boolean',
            'auto_shown_at' => 'datetime',
        ];
    }

    /**
     * The staff member or owner of the last save.
     *
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Whether there is Arabic text or a picture to read: the editor leaves "<p></p>" when emptied.
     */
    public function hasContent(): bool
    {
        $html = (string) $this->content_ar;

        return str_contains($html, '<img') || trim(html_entity_decode(strip_tags($html)), " \n\r\t\0\x0B\u{A0}") !== '';
    }
}
