<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Onboarding;
use App\Models\OnboardingTask;
use App\Models\User;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    private User $hr;

    private User $joinerUser;

    private User $bossUser;

    private Employee $joiner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrOfficer);
        $this->bossUser = $this->userWithRole(RoleName::Supervisor);
        $this->joinerUser = $this->userWithRole(RoleName::Employee);
        $boss = Employee::factory()->create(['user_id' => $this->bossUser->id]);
        $this->joiner = Employee::factory()->create(['user_id' => $this->joinerUser->id, 'manager_id' => $boss->id]);
        $this->actingAs($this->hr);
    }

    private function template(array $extra = []): int
    {
        $task = fn (string $title, string $type, string $assignee) => [
            'title' => $title, 'category' => 'hr', 'type' => $type, 'assignee_type' => $assignee, 'due_offset_days' => 2,
        ];

        return $this->postJson('/api/v1/onboarding/templates', [
            'name' => 'T'.uniqid(), 'is_active' => true,
            'tasks' => [
                $task('Policy', 'acknowledgement', 'hr'),
                $task('Orientation', 'orientation', 'manager'),
                $task('Laptop', 'equipment', 'hr'),
            ],
            ...$extra,
        ])->assertCreated()->json('data.id');
    }

    private function start(array $templates)
    {
        return $this->actingAs($this->hr)->postJson('/api/v1/onboarding', [
            'employee_id' => $this->joiner->id, 'template_ids' => $templates, 'started_on' => '2026-03-02',
        ]);
    }

    private function task(string $title): OnboardingTask
    {
        return OnboardingTask::where('title', $title)->firstOrFail();
    }

    private function set(User $user, string $title, string $status, ?string $notes = null)
    {
        return $this->actingAs($user)->patchJson("/api/v1/onboarding/tasks/{$this->task($title)->id}",
            ['status' => $status, 'notes' => $notes]);
    }

    public function test_an_employee_can_start_a_self_service_checklist_once(): void
    {
        $closed = $this->template();
        $open = $this->template(['is_self_service' => true]);
        $this->actingAs($this->joinerUser);

        $this->getJson('/api/v1/onboarding/self')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open);
        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$closed]])->assertStatus(422);
        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$open]])->assertCreated()
            ->assertJsonPath('data.started_on', '2026-03-02')
            ->assertJsonPath('data.employee.id', $this->joiner->id)
            ->assertJsonPath('data.abilities.manage', false);

        $this->getJson('/api/v1/onboarding/self')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$open]])->assertStatus(422);
    }

    public function test_the_dashboard_offers_then_tracks_own_onboarding(): void
    {
        $this->actingAs($this->joinerUser)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.personal.onboarding', null);

        $this->actingAs($this->hr);
        $open = $this->template(['is_self_service' => true]);
        $this->actingAs($this->joinerUser)->getJson('/api/v1/dashboard')
            ->assertJsonPath('data.personal.onboarding.status', 'available');

        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$open]])->assertCreated();
        $this->getJson('/api/v1/dashboard')
            ->assertJsonPath('data.personal.onboarding.status', 'in_progress')
            ->assertJsonPath('data.personal.onboarding.done', 0)
            ->assertJsonPath('data.personal.onboarding.total', 3);
    }

    public function test_self_service_closes_after_the_days_hr_sets(): void
    {
        // Joined 60 days before the frozen date.
        $this->joiner->forceFill(['joined_on' => '2026-01-01'])->save();
        $expired = $this->template(['is_self_service' => true, 'self_service_days' => 59]);
        $open = $this->template(['is_self_service' => true, 'self_service_days' => 60]);
        $this->actingAs($this->joinerUser);

        $this->getJson('/api/v1/onboarding/self')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open);
        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$expired]])->assertStatus(422);
        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$open]])->assertCreated();
    }

    public function test_self_onboarding_needs_an_employee_record(): void
    {
        $open = $this->template(['is_self_service' => true]);
        $this->actingAs($this->userWithRole(RoleName::Employee));

        $this->getJson('/api/v1/onboarding/self')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/onboarding/self', ['template_ids' => [$open]])->assertForbidden();
    }

    public function test_starting_copies_tasks_with_owners_and_due_dates(): void
    {
        $this->start([$this->template()])->assertCreated()
            ->assertJsonPath('data.tasks_total', 3)
            ->assertJsonPath('data.tasks.0.due_on', '2026-03-04')
            // A policy is always acknowledged by the joiner.
            ->assertJsonPath('data.tasks.0.assignee', $this->joinerUser->name);

        $this->assertSame(1, $this->bossUser->notifications()->count());
        $this->assertSame(1, $this->joinerUser->notifications()->count());
        $this->start([$this->template()])->assertStatus(422);
    }

    public function test_one_task_list_can_span_several_joiners(): void
    {
        $template = $this->template();
        $this->start([$template])->assertCreated();
        $second = Employee::factory()->create(['manager_id' => $this->joiner->manager_id]);
        $this->postJson('/api/v1/onboarding', [
            'employee_id' => $second->id, 'template_ids' => [$template], 'started_on' => '2026-03-02',
        ])->assertCreated();

        $this->actingAs($this->bossUser)->getJson('/api/v1/onboarding/tasks')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.assignee', $this->bossUser->name);
        $this->actingAs($this->hr)->getJson('/api/v1/onboarding/tasks')->assertOk();
    }

    public function test_a_checklist_for_another_department_is_refused(): void
    {
        $other = $this->template(['department_id' => Department::factory()->create()->id]);

        $this->start([$other])->assertStatus(422)->assertJsonValidationErrors('template_ids');
    }

    public function test_only_the_responsible_people_complete_tasks_and_progress_closes(): void
    {
        $id = $this->start([$this->template()])->json('data.id');
        $stranger = $this->userWithRole(RoleName::Employee);

        $this->set($this->hr, 'Policy', 'completed')->assertForbidden();
        $this->set($stranger, 'Orientation', 'completed')->assertForbidden();
        $this->set($this->joinerUser, 'Orientation', 'completed')->assertForbidden();
        $this->set($this->bossUser, 'Orientation', 'not_applicable')->assertForbidden();

        $this->actingAs($this->bossUser)->getJson('/api/v1/onboarding/tasks')->assertJsonPath('meta.total', 1);
        $this->set($this->bossUser, 'Orientation', 'completed')->assertOk();
        $this->set($this->joinerUser, 'Policy', 'completed')->assertOk();
        $this->set($this->hr, 'Laptop', 'completed')->assertStatus(422)->assertJsonValidationErrors('notes');
        $this->set($this->hr, 'Laptop', 'completed', 'Laptop SN123')->assertOk();

        $this->assertSame('completed', Onboarding::findOrFail($id)->status);
        $this->set($this->hr, 'Laptop', 'pending')->assertOk();
        $this->assertSame('in_progress', Onboarding::findOrFail($id)->status);
    }

    public function test_progress_is_visible_to_hr_and_the_joiner_only(): void
    {
        $id = $this->start([$this->template()])->json('data.id');
        $this->travelTo('2026-03-20 09:00:00');

        $this->actingAs($this->hr)->getJson('/api/v1/onboarding')->assertJsonPath('data.0.tasks_overdue', 3);
        $this->actingAs($this->joinerUser)->getJson('/api/v1/onboarding/mine')->assertJsonPath('data.id', $id);
        $this->getJson('/api/v1/onboarding')->assertForbidden();
        $this->actingAs($this->bossUser)->getJson("/api/v1/onboarding/{$id}")->assertNotFound();
        $this->actingAs($this->userWithRole(RoleName::Employee))->getJson("/api/v1/onboarding/{$id}")->assertNotFound();
    }

    public function test_leaving_cancels_onboarding(): void
    {
        $this->joiner->manager->update([]);
        $id = $this->start([$this->template()])->json('data.id');

        $this->actingAs($this->userWithRole(RoleName::HrAdministrator))
            ->patchJson("/api/v1/employees/{$this->joiner->id}/status", [
                'employment_status' => 'resigned', 'effective_on' => '2026-03-02', 'reason' => 'x',
            ])->assertOk();

        $this->assertSame('cancelled', Onboarding::findOrFail($id)->status);
    }

    public function test_equipment_is_recorded_and_returned(): void
    {
        $url = "/api/v1/employees/{$this->joiner->id}/equipment";
        $id = $this->postJson($url, ['item' => 'Laptop', 'serial_number' => 'SN1', 'assigned_on' => '2026-03-02'])
            ->assertCreated()->json('data.id');

        $this->patchJson("/api/v1/equipment/{$id}", ['returned_on' => '2026-01-01'])->assertStatus(422);
        $this->patchJson("/api/v1/equipment/{$id}", ['returned_on' => '2026-03-10'])->assertOk();
        $this->actingAs($this->joinerUser)->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($url, ['item' => 'X', 'assigned_on' => '2026-03-02'])->assertForbidden();
    }
}
