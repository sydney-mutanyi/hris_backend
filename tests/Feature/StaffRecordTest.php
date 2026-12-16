<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use Tests\TestCase;

/** HR and administrators are staff too: they can record themselves and so take leave. */
class StaffRecordTest extends TestCase
{
    private function payload(array $extra = []): array
    {
        return [
            'first_name' => 'Halima', 'last_name' => 'Wanjiru', 'employment_type' => 'permanent',
            'probation_status' => 'not_applicable', 'joined_on' => '2024-01-08',
            'department_id' => Department::factory()->create()->id,
            'designation_id' => Designation::factory()->create()->id,
            ...$extra,
        ];
    }

    public function test_an_hr_administrator_can_create_and_link_their_own_staff_record(): void
    {
        $hr = $this->userWithRole(RoleName::HrAdministrator);
        $users = User::count();

        $this->actingAs($hr)->postJson('/api/v1/employees', $this->payload(['link_own_account' => true]))
            ->assertCreated()->assertJsonPath('data.is_own_record', true);

        $this->assertSame($hr->id, Employee::firstOrFail()->user_id);
        // Their own account is used: no second account is made.
        $this->assertSame($users, User::count());
        $this->getJson('/api/v1/me/employee')->assertOk()->assertJsonPath('data.first_name', 'Halima');
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee.own_record_linked']);
    }

    public function test_a_second_own_record_is_refused(): void
    {
        $hr = $this->userWithRole(RoleName::HrAdministrator);
        Employee::factory()->create(['user_id' => $hr->id]);

        $this->actingAs($hr)->postJson('/api/v1/employees', $this->payload(['link_own_account' => true]))
            ->assertStatus(422)->assertJsonValidationErrors('link_own_account');
    }

    public function test_an_existing_record_cannot_be_claimed_by_update(): void
    {
        $hr = $this->userWithRole(RoleName::HrAdministrator);
        $someone = Employee::factory()->create();

        $this->actingAs($hr)->putJson("/api/v1/employees/{$someone->id}", [
            'employee_number' => $someone->employee_number, 'first_name' => $someone->first_name, 'last_name' => $someone->last_name,
            'employment_type' => $someone->employment_type->value, 'probation_status' => $someone->probation_status->value,
            'department_id' => $someone->department_id, 'designation_id' => $someone->designation_id,
            'joined_on' => $someone->joined_on->format('Y-m-d'), 'link_own_account' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('link_own_account');

        $this->assertNull($someone->refresh()->user_id);
    }
}
