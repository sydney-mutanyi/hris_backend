<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\Offboarding;
use App\Models\User;
use Tests\TestCase;

class OffboardingTest extends TestCase
{
    private User $hr;

    private User $leaverUser;

    private User $bossUser;

    private Employee $leaver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->bossUser = $this->userWithRole(RoleName::Supervisor);
        $this->leaverUser = $this->userWithRole(RoleName::Employee);
        $boss = Employee::factory()->create(['user_id' => $this->bossUser->id]);
        $this->leaver = Employee::factory()->create(['user_id' => $this->leaverUser->id, 'manager_id' => $boss->id]);
        Equipment::create([
            'employee_id' => $this->leaver->id, 'item' => 'Laptop', 'serial_number' => 'SN1',
            'assigned_on' => '2025-01-01', 'assigned_by' => $this->hr->id,
        ]);
    }

    private function start(): string
    {
        return $this->actingAs($this->hr)->postJson('/api/v1/offboarding', [
            'employee_id' => $this->leaver->id, 'exit_type' => 'resigned',
            'notice_given_on' => '2026-03-02', 'last_working_day' => '2026-03-31', 'reason' => 'New role',
        ])->assertCreated()->json('data.reference');
    }

    public function test_hr_starts_an_exit_with_a_checklist_including_equipment(): void
    {
        $ref = $this->start();

        $this->getJson("/api/v1/offboarding/{$ref}")->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonCount(8, 'data.tasks')
            ->assertJsonFragment(['title' => 'Collect Laptop (serial SN1)']);

        // A second exit cannot run alongside.
        $this->postJson('/api/v1/offboarding', [
            'employee_id' => $this->leaver->id, 'exit_type' => 'resigned', 'last_working_day' => '2026-03-31',
        ])->assertStatus(422);
    }

    public function test_the_employee_and_supervisor_see_the_exit_but_not_the_interview(): void
    {
        $ref = $this->start();
        $this->putJson("/api/v1/offboarding/{$ref}/interview", [
            'held_on' => '2026-03-20', 'main_reason' => 'career_growth', 'would_return' => true, 'would_recommend' => true,
        ])->assertOk();

        $this->actingAs($this->leaverUser)->getJson("/api/v1/offboarding/{$ref}")->assertOk()
            ->assertJsonPath('data.exit_interview', null);
        $this->actingAs($this->bossUser)->getJson("/api/v1/offboarding/{$ref}")->assertOk();

        $stranger = $this->userWithRole(RoleName::Employee);
        Employee::factory()->create(['user_id' => $stranger->id]);
        $this->actingAs($stranger)->getJson("/api/v1/offboarding/{$ref}")->assertNotFound();
    }

    public function test_only_the_responsible_person_or_hr_ticks_a_task(): void
    {
        $ref = $this->start();
        $offboarding = Offboarding::firstOrFail();
        $handover = $offboarding->tasks()->where('assignee_type', 'employee')->firstOrFail();
        $planning = $offboarding->tasks()->where('assignee_type', 'manager')->firstOrFail();

        $this->actingAs($this->leaverUser)->patchJson("/api/v1/offboarding/{$ref}/tasks/{$planning->id}", ['status' => 'completed'])
            ->assertForbidden();
        $this->actingAs($this->leaverUser)->patchJson("/api/v1/offboarding/{$ref}/tasks/{$handover->id}", ['status' => 'completed'])
            ->assertOk();
        $this->actingAs($this->bossUser)->patchJson("/api/v1/offboarding/{$ref}/tasks/{$planning->id}", ['status' => 'completed'])
            ->assertOk();
    }

    public function test_completing_ends_employment_once_clearance_is_done_and_the_day_has_come(): void
    {
        $ref = $this->start();

        $this->postJson("/api/v1/offboarding/{$ref}/complete", ['deactivate_account' => true])->assertStatus(422);

        foreach (Offboarding::firstOrFail()->tasks as $task) {
            $this->patchJson("/api/v1/offboarding/{$ref}/tasks/{$task->id}", ['status' => 'completed'])->assertOk();
        }

        $this->assertNotNull(Equipment::firstOrFail()->returned_on);
        // Still before the last working day.
        $this->postJson("/api/v1/offboarding/{$ref}/complete", ['deactivate_account' => true])->assertStatus(422);

        $this->travelTo('2026-03-31 17:00:00');
        $this->postJson("/api/v1/offboarding/{$ref}/complete", ['deactivate_account' => true])->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame('resigned', $this->leaver->refresh()->employment_status->value);
        $this->assertFalse($this->leaverUser->refresh()->is_active);
    }

    public function test_an_employee_can_give_notice_once(): void
    {
        $this->actingAs($this->leaverUser)->postJson('/api/v1/offboarding/resign', [
            'last_working_day' => '2026-04-01', 'reason' => 'Moving abroad',
        ])->assertCreated()->assertJsonPath('data.exit_type', 'resigned')->assertJsonPath('data.raised_by_employee', true);

        $this->postJson('/api/v1/offboarding/resign', ['last_working_day' => '2026-04-01'])->assertStatus(422);
        $this->getJson('/api/v1/offboarding/mine')->assertOk()->assertJsonPath('data.last_working_day', '2026-04-01');
    }
}
