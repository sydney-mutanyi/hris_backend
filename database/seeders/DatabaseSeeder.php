<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Seeds reference data only. No user accounts are ever seeded. */
    public function run(): void
    {
        $this->call([RolesAndPermissionsSeeder::class, DocumentCategorySeeder::class, LeaveTypeSeeder::class, OnboardingTemplateSeeder::class, PerformanceScaleSeeder::class, ContractTemplateSeeder::class]);
    }
}
