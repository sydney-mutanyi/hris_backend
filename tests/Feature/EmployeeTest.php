<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmployeeTest extends TestCase
{
    private function payload(array $extra = []): array
    {
        return [
            'first_name' => 'Amina',
            'last_name' => 'Otieno',
            'employment_type' => 'permanent',
            'probation_status' => 'on_probation',
            'department_id' => Department::factory()->create()->id,
            'designation_id' => Designation::factory()->create()->id,
            'joined_on' => '2026-01-05',
            ...$extra,
        ];
    }

    private function updatePayload(Employee $e, array $extra = []): array
    {
        return [
            'employee_number' => $e->employee_number,
            'first_name' => $e->first_name,
            'last_name' => $e->last_name,
            'employment_type' => $e->employment_type->value,
            'probation_status' => $e->probation_status->value,
            'department_id' => $e->department_id,
            'designation_id' => $e->designation_id,
            'manager_id' => $e->manager_id,
            'joined_on' => $e->joined_on->format('Y-m-d'),
            ...$extra,
        ];
    }

    private function hr(): User
    {
        return $this->userWithRole(RoleName::HrAdministrator);
    }

    /** An account with a linked employee record. */
    private function staff(RoleName $role = RoleName::Employee, array $attributes = []): array
    {
        $user = $this->userWithRole($role);
        $employee = Employee::factory()->create(['user_id' => $user->id, ...$attributes]);

        return [$user, $employee];
    }

    public function test_hr_creates_records_with_generated_unique_numbers_and_history(): void
    {
        $this->actingAs($this->hr());

        $first = $this->postJson('/api/v1/employees', $this->payload(['personal_phone' => '+254 700 000000']))
            ->assertCreated()
            ->assertJsonPath('data.employee_number', 'EMP-0001')
            ->assertJsonPath('data.employment_status', 'active')
            ->assertJsonPath('data.personal.personal_phone', '+254 700 000000')
            ->json('data.id');

        $this->postJson('/api/v1/employees', $this->payload())->assertJsonPath('data.employee_number', 'EMP-0002');
        $this->postJson('/api/v1/employees', $this->payload(['employee_number' => 'EMP-0001']))
            ->assertStatus(422)->assertJsonValidationErrors('employee_number');

        $this->getJson("/api/v1/employees/{$first}/history")->assertOk()
            ->assertJsonPath('data.0.change_type', 'hired')
            ->assertJsonPath('data.0.effective_on', '2026-01-05');
    }

    public function test_creation_is_validated(): void
    {
        $designation = Designation::factory()->create(['department_id' => Department::factory()]);

        $this->actingAs($this->hr())->postJson('/api/v1/employees', [])->assertStatus(422)
            ->assertJsonValidationErrors(['first_name', 'last_name', 'department_id', 'designation_id', 'joined_on', 'employment_type']);

        $this->postJson('/api/v1/employees', $this->payload(['designation_id' => $designation->id]))
            ->assertStatus(422)->assertJsonValidationErrors('designation_id');
        $this->postJson('/api/v1/employees', $this->payload([
            'contract_start_on' => '2026-06-01', 'contract_end_on' => '2026-01-01', 'date_of_birth' => '2999-01-01',
        ]))->assertStatus(422)->assertJsonValidationErrors(['date_of_birth']);
    }

    public function test_an_account_can_be_created_with_the_record_and_gets_only_the_basic_role(): void
    {
        Notification::fake();

        $this->actingAs($this->hr())
            ->postJson('/api/v1/employees', $this->payload(['account_email' => 'Amina@Example.com']))
            ->assertCreated()->assertJsonPath('data.account.email', 'amina@example.com');

        $user = User::where('email', 'amina@example.com')->firstOrFail();
        $this->assertSame(['Employee'], $user->roles->pluck('name')->all());
        Notification::assertSentTo($user, InvitationNotification::class);
    }

    public function test_account_linking_rules(): void
    {
        $hr = $this->hr();
        $admin = $this->superAdmin();
        $spare = $this->userWithRole();
        [$taken] = $this->staff();
        $employee = Employee::factory()->create();
        $this->actingAs($hr);
        $url = "/api/v1/employees/{$employee->id}/account";

        foreach ([$admin->email, $hr->email, $taken->email] as $email) {
            $this->postJson($url, ['account_email' => $email])->assertStatus(422);
        }

        $this->postJson($url, ['account_email' => $spare->email])->assertOk();
        $this->postJson($url, ['account_email' => 'second@example.com'])->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'second@example.com']);
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.account', null);
        $this->assertTrue($spare->fresh()->is_active);
    }

    public function test_reporting_lines_cannot_loop(): void
    {
        $this->actingAs($this->hr());
        $a = Employee::factory()->create();
        $b = Employee::factory()->create(['manager_id' => $a->id]);
        $c = Employee::factory()->create(['manager_id' => $b->id]);

        foreach ([$a->id, $b->id, $c->id] as $manager) {
            $this->putJson("/api/v1/employees/{$a->id}", $this->updatePayload($a, ['manager_id' => $manager]))
                ->assertStatus(422)->assertJsonValidationErrors('manager_id');
        }

        $this->putJson("/api/v1/employees/{$c->id}", $this->updatePayload($c, ['manager_id' => $a->id]))->assertOk();
    }

    public function test_updates_record_readable_history_and_keep_personal_values_out_of_the_audit_log(): void
    {
        $this->actingAs($this->hr());
        $employee = Employee::factory()->create();
        $target = Department::factory()->create(['name' => 'Finance']);

        $this->putJson("/api/v1/employees/{$employee->id}", $this->updatePayload($employee, [
            'department_id' => $target->id, 'residential_address' => 'Secret Street 1',
            'effective_on' => '2026-03-01', 'reason' => 'Transfer',
        ]))->assertOk();

        $entry = $this->getJson("/api/v1/employees/{$employee->id}/history")->json('data.0');
        $this->assertSame('Finance', $entry['changes']['Department']['to']);
        $this->assertSame('Transfer', $entry['reason']);
        $this->assertStringNotContainsString('Secret Street', AuditLog::all()->toJson());
    }

    public function test_each_role_sees_only_its_scope_and_others_are_not_found(): void
    {
        $parent = Department::factory()->create();
        $child = Department::factory()->create(['parent_id' => $parent->id]);
        [$headUser, $head] = $this->staff(RoleName::DepartmentHead, ['department_id' => $parent->id]);
        $parent->update(['head_employee_id' => $head->id]);
        [$bossUser, $boss] = $this->staff(RoleName::Supervisor);
        [$workerUser, $worker] = $this->staff(attributes: ['department_id' => $child->id]);
        $report = Employee::factory()->create(['manager_id' => $boss->id]);
        $stranger = Employee::factory()->create();

        $ids = fn (User $u) => collect($this->actingAs($u)->getJson('/api/v1/employees?per_page=100')
            ->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$head->id, $worker->id], $ids($headUser));
        $this->assertSame([$boss->id, $report->id], $ids($bossUser));
        $this->assertCount(5, $ids($this->hr()));

        // Changing the ID in the request reveals nothing.
        foreach ([[$headUser, $stranger], [$bossUser, $worker], [$workerUser, $stranger]] as [$user, $target]) {
            $this->actingAs($user);
            $this->getJson("/api/v1/employees/{$target->id}")->assertNotFound();
            $this->getJson("/api/v1/employees/{$target->id}/history")->assertNotFound();
            $this->getJson("/api/v1/employees/{$target->id}/documents")->assertNotFound();
            $this->putJson("/api/v1/employees/{$target->id}", [])->assertNotFound();
        }

        $this->actingAs($workerUser)->getJson('/api/v1/employees')->assertForbidden();
        $this->getJson("/api/v1/employees/{$worker->id}")->assertOk();
        $this->getJson('/api/v1/me/employee')->assertOk()->assertJsonPath('data.id', $worker->id);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.employee_id', $worker->id);
    }

    public function test_a_former_head_loses_departmental_access(): void
    {
        [$user, $head] = $this->staff(RoleName::DepartmentHead);
        $head->department->update(['head_employee_id' => $head->id]);
        $colleague = Employee::factory()->create(['department_id' => $head->department_id]);

        $this->actingAs($user)->getJson("/api/v1/employees/{$colleague->id}")->assertOk();
        $head->forceFill(['employment_status' => 'resigned'])->save();
        $this->actingAs($user->fresh())->getJson("/api/v1/employees/{$colleague->id}")->assertNotFound();
    }

    public function test_personal_details_are_limited_to_hr_and_the_person(): void
    {
        [$bossUser, $boss] = $this->staff(RoleName::Supervisor);
        [$workerUser, $worker] = $this->staff(attributes: ['manager_id' => $boss->id, 'personal_phone' => '0700']);
        $url = "/api/v1/employees/{$worker->id}";

        $this->actingAs($bossUser)->getJson($url)->assertOk()
            ->assertJsonMissingPath('data.personal')
            ->assertJsonMissingPath('data.emergency_contacts')
            ->assertJsonMissingPath('data.next_of_kin');

        foreach ([$workerUser, $this->hr(), $this->userWithRole(RoleName::HrOfficer), $this->superAdmin()] as $user) {
            $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('data.personal.personal_phone', '0700');
        }

        $this->actingAs($this->hr());
        $this->assertStringNotContainsString('0700', $this->getJson('/api/v1/employees')->getContent());
    }

    public function test_super_administrators_manage_records_including_personal_data(): void
    {
        $this->actingAs($this->superAdmin());

        $id = $this->postJson('/api/v1/employees', $this->payload(['gender' => 'Female']))->assertCreated()->json('data.id');
        $this->putJson("/api/v1/employees/{$id}/contacts", ['emergency_contacts' => [], 'next_of_kin' => []])
            ->assertOk();
    }

    public function test_only_record_managers_change_records(): void
    {
        $employee = Employee::factory()->create();

        $this->actingAs($this->userWithRole(RoleName::HrOfficer));
        $url = "/api/v1/employees/{$employee->id}";
        $this->postJson('/api/v1/employees', $this->payload())->assertForbidden();
        $this->putJson($url, $this->updatePayload($employee))->assertForbidden();
        $this->patchJson("{$url}/status", [])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->postJson("{$url}/account", ['account_email' => 'a@b.com'])->assertForbidden();
        $this->getJson('/api/v1/employees?archived=1')->assertForbidden();

        [$user, $own] = $this->staff();
        $this->actingAs($user)->putJson("/api/v1/employees/{$own->id}", $this->updatePayload($own))->assertForbidden();
    }

    public function test_leaving_requires_reassignment_then_deactivates_the_account(): void
    {
        $this->actingAs($this->hr());
        [$user, $leaver] = $this->staff();
        $report = Employee::factory()->create(['manager_id' => $leaver->id]);
        $leaver->department->update(['head_employee_id' => $leaver->id]);
        $leave = [
            'employment_status' => 'resigned', 'effective_on' => '2026-10-31',
            'reason' => 'Resigned', 'deactivate_account' => true,
        ];

        $this->patchJson("/api/v1/employees/{$leaver->id}/status", $leave)->assertStatus(422);

        $report->update(['manager_id' => null]);
        $leaver->department->update(['head_employee_id' => null]);

        $this->patchJson("/api/v1/employees/{$leaver->id}/status", $leave)
            ->assertOk()->assertJsonPath('data.employment_status', 'resigned');
        $this->assertFalse($user->fresh()->is_active);
        $this->assertDatabaseHas('employment_histories', ['employee_id' => $leaver->id, 'change_type' => 'status_changed']);
    }

    public function test_hr_cannot_deactivate_a_more_privileged_account_through_status(): void
    {
        $admin = $this->superAdmin();
        $record = Employee::factory()->create(['user_id' => $admin->id]);

        $this->actingAs($this->hr())->patchJson("/api/v1/employees/{$record->id}/status", [
            'employment_status' => 'terminated', 'effective_on' => '2026-10-31',
            'reason' => 'x', 'deactivate_account' => true,
        ])->assertStatus(422);

        $this->assertTrue($admin->fresh()->is_active);
        $this->assertSame('active', $record->fresh()->employment_status->value);
    }

    public function test_hr_changes_a_reporting_manager_with_a_reason_and_it_is_recorded(): void
    {
        $this->actingAs($this->hr());
        $old = Employee::factory()->create();
        $new = Employee::factory()->create();
        $employee = Employee::factory()->create(['manager_id' => $old->id]);
        $url = "/api/v1/employees/{$employee->id}/manager";

        $this->patchJson($url, ['manager_id' => $new->id, 'effective_on' => '2026-12-01'])->assertStatus(422);
        $this->patchJson($url, ['manager_id' => $old->id, 'effective_on' => '2026-12-01', 'reason' => 'x'])->assertStatus(422);
        $this->patchJson($url, ['manager_id' => $employee->id, 'effective_on' => '2026-12-01', 'reason' => 'x'])->assertStatus(422);

        $this->patchJson($url, ['manager_id' => $new->id, 'effective_on' => '2026-12-01', 'reason' => 'Team restructure'])
            ->assertOk()->assertJsonPath('data.manager.id', $new->id);

        $this->assertDatabaseHas('employment_histories', [
            'employee_id' => $employee->id, 'change_type' => 'details_changed', 'reason' => 'Team restructure',
        ]);
        $this->patchJson($url, ['manager_id' => null, 'effective_on' => '2026-12-02', 'reason' => 'Now reports to nobody'])->assertOk();
        $this->assertNull($employee->fresh()->manager_id);
    }

    public function test_the_impact_counts_open_leave_and_direct_reports(): void
    {
        $this->actingAs($this->hr());
        $manager = Employee::factory()->create();
        Employee::factory()->create(['manager_id' => $manager->id]);

        $this->getJson("/api/v1/employees/{$manager->id}/manager-impact")
            ->assertOk()->assertJsonPath('data.direct_reports', 1)->assertJsonPath('data.open_leave', 0);
    }

    public function test_nobody_changes_their_own_reporting_manager_or_without_permission(): void
    {
        [$user, $own] = $this->staff(RoleName::HrAdministrator);
        $this->actingAs($user)->patchJson("/api/v1/employees/{$own->id}/manager", [])->assertForbidden();

        $other = Employee::factory()->create();
        $this->actingAs($this->userWithRole())->patchJson("/api/v1/employees/{$other->id}/manager", [])->assertNotFound();
    }

    public function test_nobody_changes_their_own_status(): void
    {
        [$user, $own] = $this->staff(RoleName::HrAdministrator);

        $this->actingAs($user)->patchJson("/api/v1/employees/{$own->id}/status", [])->assertForbidden();
    }

    public function test_only_former_employees_are_archived_and_can_be_restored(): void
    {
        $this->actingAs($this->hr());
        $employee = Employee::factory()->create();
        $url = "/api/v1/employees/{$employee->id}";

        $this->deleteJson($url)->assertStatus(422);
        $employee->forceFill(['employment_status' => 'retired'])->save();
        $this->deleteJson($url)->assertOk();

        $this->assertSoftDeleted($employee);
        $this->getJson('/api/v1/employees')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/employees?archived=1')->assertJsonPath('meta.total', 1);
        $this->actingAs($this->userWithRole(RoleName::HrOfficer))->getJson($url)->assertNotFound();
        $this->actingAs($this->hr())->postJson("{$url}/restore")->assertOk()->assertJsonPath('data.archived_at', null);
    }

    public function test_search_and_filters(): void
    {
        $this->actingAs($this->hr());
        $a = Employee::factory()->create(['first_name' => 'Amina', 'last_name' => 'Otieno', 'employment_type' => 'intern']);
        $b = Employee::factory()->create(['first_name' => 'Brian', 'last_name' => 'Kamau']);

        $total = fn (string $query) => $this->getJson("/api/v1/employees?{$query}")->assertOk()->json('meta.total');

        $this->assertSame(1, $total('search=amina+otieno'));
        $this->assertSame(1, $total('search='.$b->employee_number));
        $this->assertSame(0, $total('search=%25'));
        $this->assertSame(1, $total("department_id={$a->department_id}"));
        $this->assertSame(1, $total("designation_id={$b->designation_id}"));
        $this->assertSame(1, $total('employment_type=intern'));
        $this->assertSame(2, $total('employment_status=active'));
        $this->getJson('/api/v1/employees?sort=-last_name')->assertJsonPath('data.0.id', $a->id);
        $this->getJson('/api/v1/employees?sort=date_of_birth')->assertStatus(422);
    }

    public function test_contacts_are_replaced_and_validated(): void
    {
        $this->actingAs($this->hr());
        $employee = Employee::factory()->create();
        $url = "/api/v1/employees/{$employee->id}/contacts";
        $good = [
            'emergency_contacts' => [['name' => 'Joy', 'relationship' => 'Sister', 'phone' => '0711']],
            'next_of_kin' => [['full_name' => 'Joy O', 'relationship' => 'Sister', 'email' => 'joy@example.com']],
        ];

        $this->putJson($url, $good)->assertOk()->assertJsonCount(1, 'data.emergency_contacts');
        $this->putJson($url, $good)->assertOk()->assertJsonCount(1, 'data.next_of_kin');
        $this->putJson($url, ['emergency_contacts' => [], 'next_of_kin' => [['full_name' => 'A', 'relationship' => 'B']]])
            ->assertStatus(422)->assertJsonValidationErrors('next_of_kin.0.phone');
        $this->assertDatabaseCount('employee_emergency_contacts', 1);
    }
}
