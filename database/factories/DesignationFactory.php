<?php

namespace Database\Factories;

use App\Models\Designation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Designation> */
class DesignationFactory extends Factory
{
    public function definition(): array
    {
        return ['title' => 'Designation '.fake()->unique()->numberBetween(1, 100000)];
    }
}
