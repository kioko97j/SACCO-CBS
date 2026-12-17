<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ChartOfAccountsSeeder::class,
            BranchBootstrapSeeder::class,
            AccessControlSeeder::class,
            ReferenceDataSeeder::class,
        ]);
        if (! app()->isProduction() && env('SEED_DEMO_DATA', true)) {
            $this->call(DemoDataSeeder::class);
        }
        $this->call(ExtendedModulesSeeder::class);
    }
}
