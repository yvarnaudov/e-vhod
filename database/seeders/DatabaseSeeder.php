<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Demo data only outside production (see DemoSeeder). Real installs create tenants by registration.
        if (! app()->isProduction()) {
            $this->call(DemoSeeder::class);
        }
    }
}
