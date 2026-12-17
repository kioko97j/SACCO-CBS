<?php

namespace Database\Seeders;

use App\Models\Branch;
use Illuminate\Database\Seeder;

/** Head office must exist before users are created (users belong to a branch). */
class BranchBootstrapSeeder extends Seeder
{
    public function run(): void
    {
        Branch::firstOrCreate(['code' => '01'], ['name' => 'Head Office - Nairobi', 'county' => 'Nairobi', 'type' => 'branch', 'is_active' => true]);
    }
}
