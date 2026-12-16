<?php

namespace Database\Seeders;

use App\Models\LeaveType;
use Illuminate\Database\Seeder;

/**
 * Type names only. No entitlements are assumed: a type cannot be applied for
 * until HR creates a policy for it.
 */
class LeaveTypeSeeder extends Seeder
{
    public function run(): void
    {
        if (LeaveType::query()->exists()) {
            return;
        }

        foreach ([
            ['Annual leave', 'ANNUAL', true], ['Sick leave', 'SICK', true], ['Maternity leave', 'MATERNITY', true],
            ['Paternity leave', 'PATERNITY', true], ['Compassionate leave', 'COMPASSIONATE', true],
            ['Unpaid leave', 'UNPAID', false],
        ] as [$name, $code, $paid]) {
            LeaveType::create(['name' => $name, 'code' => $code, 'is_paid' => $paid]);
        }
    }
}
