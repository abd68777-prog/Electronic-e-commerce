<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Production data always; demo data only in local and staging.
     */
    public function run(): void
    {
        $this->call(ProductionSeeder::class);

        if (app()->environment(['local', 'staging'])) {
            $this->call(DemoSeeder::class);
        }
    }
}
