<?php

namespace Database\Seeders;

use App\Models\PerformanceRatingLevel;
use Illuminate\Database\Seeder;

/** A starting scale of 1 to 5. HR may change it; an existing scale is left alone. */
class PerformanceScaleSeeder extends Seeder
{
    public function run(): void
    {
        if (PerformanceRatingLevel::query()->exists()) {
            return;
        }

        $labels = ['Unsatisfactory', 'Needs improvement', 'Meets expectations', 'Exceeds expectations', 'Outstanding'];

        foreach ($labels as $i => $label) {
            PerformanceRatingLevel::create(['value' => $i + 1, 'label' => $label]);
        }
    }
}
