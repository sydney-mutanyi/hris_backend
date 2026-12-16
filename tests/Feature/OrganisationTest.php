<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use Tests\TestCase;

class OrganisationTest extends TestCase
{
    public function test_hr_creates_and_updates_departments(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $head = Employee::factory()->create();

        $id = $this->postJson('/api/v1/departments', ['name' => 'ICT', 'code' => 'ict', 'head_employee_id' => $head->id])
            ->assertCreated()
            ->assertJsonPath('data.code', 'ICT')
            ->assertJsonPath('data.head.id', $head->id)
            ->json('data.id');

        $this->putJson("/api/v1/departments/{$id}", ['name' => 'Technology', 'code' => 'ICT'])
            ->assertOk()->assertJsonPath('data.name', 'Technology');
        $this->postJson('/api/v1/departments', ['name' => 'Technology', 'code' => 'ICT'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'code']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'department.created']);

        // Heading a department does not grant any role.
        $this->assertDatabaseCount('model_has_roles', 1);
    }

    public function test_department_loops_are_rejected(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $a = Department::factory()->create();
        $b = Department::factory()->create(['parent_id' => $a->id]);
        $c = Department::factory()->create(['parent_id' => $b->id]);

        foreach ([$a->id, $c->id] as $parent) {
            $this->putJson("/api/v1/departments/{$a->id}", ['name' => $a->name, 'code' => $a->code, 'parent_id' => $parent])
                ->assertStatus(422)->assertJsonValidationErrors('parent_id');
        }
    }

    public function test_a_department_with_current_employees_cannot_be_deactivated(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $busy = Employee::factory()->create()->department;
        $empty = Department::factory()->create();

        $this->patchJson("/api/v1/departments/{$busy->id}/status", ['is_active' => false])->assertStatus(422);
        $this->patchJson("/api/v1/departments/{$empty->id}/status", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_designation_titles_are_unique_within_a_department(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $one = Department::factory()->create();
        $two = Department::factory()->create();

        $this->postJson('/api/v1/designations', ['title' => 'Officer', 'department_id' => $one->id])->assertCreated();
        $this->postJson('/api/v1/designations', ['title' => 'Officer', 'department_id' => $two->id])->assertCreated();
        $this->postJson('/api/v1/designations', ['title' => 'Officer', 'department_id' => $one->id])->assertStatus(422);
        $this->postJson('/api/v1/designations', ['title' => 'Clerk'])->assertCreated();
        $this->postJson('/api/v1/designations', ['title' => 'Clerk'])->assertStatus(422);
    }

    public function test_a_designation_can_be_saved_with_its_active_flag(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        // The exact body the form sends.
        $body = ['title' => 'Analyst', 'description' => null, 'department_id' => null, 'is_active' => true];

        $id = $this->postJson('/api/v1/designations', $body)->assertCreated()->json('data.id');
        $this->putJson("/api/v1/designations/{$id}", [...$body, 'is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_a_designation_cannot_move_away_from_its_holders(): void
    {
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $employee = Employee::factory()->create();
        $other = Department::factory()->create();
        $designation = $employee->designation;

        $this->putJson("/api/v1/designations/{$designation->id}", ['title' => $designation->title, 'department_id' => $other->id])
            ->assertStatus(422)->assertJsonValidationErrors('department_id');
    }

    public function test_only_permitted_roles_read_and_change_the_organisation(): void
    {
        $department = Department::factory()->create();
        $designation = Designation::factory()->create();

        $this->actingAs($this->userWithRole(RoleName::Employee));
        $this->getJson('/api/v1/departments')->assertForbidden();
        $this->getJson('/api/v1/designations')->assertForbidden();

        foreach ([RoleName::HrOfficer, RoleName::DepartmentHead, RoleName::Employee] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->postJson('/api/v1/departments', ['name' => 'X', 'code' => 'X'])->assertForbidden();
            $this->putJson("/api/v1/departments/{$department->id}", ['name' => 'X', 'code' => 'X'])->assertForbidden();
            $this->patchJson("/api/v1/departments/{$department->id}/status", ['is_active' => false])->assertForbidden();
            $this->postJson('/api/v1/designations', ['title' => 'X'])->assertForbidden();
            $this->putJson("/api/v1/designations/{$designation->id}", ['title' => 'X'])->assertForbidden();
        }
    }

    public function test_headcounts_are_hidden_outside_the_viewers_scope(): void
    {
        $user = $this->userWithRole(RoleName::DepartmentHead);
        $mine = Employee::factory()->create(['user_id' => $user->id]);
        $mine->department->update(['head_employee_id' => $mine->id]);
        $other = Employee::factory()->create()->department;

        $rows = collect($this->actingAs($user)->getJson('/api/v1/departments')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(1, $rows[$mine->department_id]['employees_count']);
        $this->assertNull($rows[$other->id]['employees_count']);
    }
}
