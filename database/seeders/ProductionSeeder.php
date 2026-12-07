<?php

namespace Database\Seeders;

use App\Enums\PageKey;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Smartlife\Locations\Database\Seeders\LocationsSeeder;

/**
 * Data every environment needs: locations, the owner account, default settings and the
 * static pages. Safe to run again: it never duplicates rows or overwrites admin changes.
 */
class ProductionSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(LocationsSeeder::class);

        $this->seedOwner();
        $this->seedSettings();
        $this->seedPages();
    }

    private function seedOwner(): void
    {
        if (User::query()->where('type', UserType::Owner)->exists()) {
            return;
        }

        $owner = config('smartlife.owner');

        if (blank($owner['name'] ?? null) || blank($owner['email'] ?? null) || blank($owner['password'] ?? null)) {
            $this->command?->warn('OWNER_NAME, OWNER_EMAIL and OWNER_PASSWORD must be set to create the owner account; skipped.');

            return;
        }

        User::create([
            'name' => $owner['name'],
            'email' => $owner['email'],
            'password' => $owner['password'],
            'type' => UserType::Owner,
            'status' => UserStatus::Active,
            'locale' => 'ar',
        ]);
    }

    private function seedSettings(): void
    {
        $defaults = [
            'store.info' => [
                'name_ar' => 'Smart Life',
                'name_en' => 'Smart Life',
                'logo_path' => null,
                'whatsapp' => null,
                'phone' => null,
                'address_ar' => null,
                'address_en' => null,
                'map' => ['lat' => null, 'lng' => null],
                'email' => null,
                'social' => (object) [],
            ],
            'payments.methods' => [
                'cod' => true,
                'shamcash' => true,
            ],
            'payments.shamcash' => [
                'account_number' => '',
                'account_name' => '',
                'qr_path' => null,
                'instructions_ar' => null,
                'instructions_en' => null,
            ],
        ];

        foreach ($defaults as $key => $value) {
            Setting::query()->firstOrCreate(['key' => $key], ['value' => $value]);
        }
    }

    private function seedPages(): void
    {
        $titles = [
            PageKey::About->value => ['من نحن', 'About us'],
            PageKey::Contact->value => ['تواصل معنا', 'Contact us'],
            PageKey::Warranty->value => ['سياسة الضمان والاستبدال', 'Warranty and exchange policy'],
            PageKey::Terms->value => ['الشروط والخصوصية', 'Terms and privacy'],
        ];

        foreach ($titles as $key => [$titleAr, $titleEn]) {
            Page::query()->firstOrCreate(['key' => $key], [
                'title_ar' => $titleAr,
                'title_en' => $titleEn,
                'content_ar' => '',
                'content_en' => '',
            ]);
        }
    }
}
