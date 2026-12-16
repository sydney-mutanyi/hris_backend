<?php

namespace Database\Seeders;

use App\Models\DocumentCategory;
use Illuminate\Database\Seeder;

/** Starting categories from the specification. Existing rows are left alone. */
class DocumentCategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'Employment contract', 'Identification document', 'Academic certificate',
            'Professional certification', 'Other HR document',
        ] as $name) {
            DocumentCategory::firstOrCreate(['name' => $name]);
        }
    }
}
