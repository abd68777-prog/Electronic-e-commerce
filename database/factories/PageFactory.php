<?php

namespace Database\Factories;

use App\Enums\PageKey;
use App\Models\Page;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Page>
 */
class PageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->randomElement(PageKey::cases()),
            'title_ar' => 'صفحة',
            'title_en' => 'Page',
            'content_ar' => '<p>محتوى</p>',
            'content_en' => '<p>Content</p>',
            'is_visible' => true,
            'auto_shown_at' => now(),
        ];
    }
}
