<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Employee> */
class EmployeeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'employee_number' => 'T-'.fake()->unique()->numberBetween(1, 1000000),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'employment_type' => 'permanent',
            'department_id' => Department::factory(),
            'designation_id' => Designation::factory(),
            'joined_on' => '2025-01-06',
        ];
    }
}
