<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\Onboarding;
use App\Models\OnboardingTask;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** What a new starter does for themselves: hand in documents, fill in details, follow their checklist. */
class SelfOnboardingTest extends TestCase
{
    private User $hr;

    private User $joinerUser;

    private Employee $joiner;

    private DocumentCategory $shared;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->joinerUser = $this->userWithRole(RoleName::Employee);
        $this->joiner = Employee::factory()->create(['user_id' => $this->joinerUser->id]);
        $this->shared = DocumentCategory::create(['name' => 'National ID', 'visible_to_employee' => true]);
    }

    private function handIn(Employee $employee, array $extra = [])
    {
        return $this->post("/api/v1/employees/{$employee->id}/documents", [
            'document_category_id' => $this->shared->id, 'title' => 'My ID',
            'file' => UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"),
            ...$extra,
        ], ['Accept' => 'application/json']);
    }

    private function documentsStep(): array
    {
        $steps = $this->actingAs($this->hr)->getJson("/api/v1/employees/{$this->joiner->id}/lifecycle")->json('data.steps');

        return collect($steps)->firstWhere('key', 'documents');
    }

    public function test_an_employee_hands_in_a_document_that_waits_for_hr(): void
    {
        $id = $this->actingAs($this->joinerUser)->handIn($this->joiner)->assertCreated()
            ->assertJsonPath('data.status', 'pending')->json('data.id');

        $this->assertDatabaseHas('audit_logs', ['action' => 'document.submitted']);
        $this->assertFalse($this->documentsStep()['done']);
        $this->assertStringContainsString('waiting for HR', $this->documentsStep()['detail']);

        // They see it in their own list, marked as waiting.
        $this->actingAs($this->joinerUser)->getJson("/api/v1/employees/{$this->joiner->id}/documents")
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'pending');
    }

    public function test_employees_only_hand_in_to_shared_categories_and_never_replace(): void
    {
        $private = DocumentCategory::create(['name' => 'HR notes', 'visible_to_employee' => false]);
        $this->actingAs($this->joinerUser);

        $this->handIn($this->joiner, ['document_category_id' => $private->id])->assertStatus(422);
        $existing = $this->joiner->documents()->create([
            'document_category_id' => $this->shared->id, 'title' => 'Old',
            'disk' => 'local', 'path' => 'x', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf',
            'size' => 1, 'checksum' => 'x', 'uploaded_by' => $this->hr->id,
        ]);
        $this->handIn($this->joiner, ['replaces_id' => $existing->id])->assertStatus(422);
    }

    public function test_nobody_hands_in_to_someone_elses_file(): void
    {
        $other = Employee::factory()->create();

        $this->actingAs($this->joinerUser)->handIn($other)->assertNotFound();
    }

    public function test_hr_accepts_and_the_step_counts_it(): void
    {
        $id = $this->actingAs($this->joinerUser)->handIn($this->joiner)->json('data.id');
        $url = "/api/v1/employees/{$this->joiner->id}/documents/{$id}/review";

        // The employee cannot check their own.
        $this->postJson($url, ['decision' => 'verified'])->assertForbidden();

        $this->actingAs($this->hr)->postJson($url, ['decision' => 'verified'])->assertOk()
            ->assertJsonPath('data.status', 'verified')->assertJsonPath('data.reviewed_by', $this->hr->name);
        $this->assertTrue($this->documentsStep()['done']);

        // Checked once only.
        $this->postJson($url, ['decision' => 'rejected', 'note' => 'x'])->assertNotFound();
    }

    public function test_hr_returns_with_a_reason_the_employee_sees(): void
    {
        $id = $this->actingAs($this->joinerUser)->handIn($this->joiner)->json('data.id');
        $url = "/api/v1/employees/{$this->joiner->id}/documents/{$id}/review";

        $this->actingAs($this->hr)->postJson($url, ['decision' => 'rejected'])->assertStatus(422);
        $this->postJson($url, ['decision' => 'rejected', 'note' => 'The scan is unreadable.'])->assertOk();

        $this->actingAs($this->joinerUser)->getJson("/api/v1/employees/{$this->joiner->id}/documents")
            ->assertJsonPath('data.0.status', 'rejected')->assertJsonPath('data.0.review_note', 'The scan is unreadable.');
        $this->assertFalse($this->documentsStep()['done']);
    }

    public function test_an_employee_withdraws_only_what_still_waits(): void
    {
        $pending = $this->actingAs($this->joinerUser)->handIn($this->joiner)->json('data.id');
        $accepted = $this->handIn($this->joiner, ['title' => 'Certificate'])->json('data.id');
        $this->actingAs($this->hr)->postJson("/api/v1/employees/{$this->joiner->id}/documents/{$accepted}/review", ['decision' => 'verified']);

        $this->actingAs($this->joinerUser)->deleteJson("/api/v1/employees/{$this->joiner->id}/documents/{$accepted}")->assertNotFound();
        $this->deleteJson("/api/v1/employees/{$this->joiner->id}/documents/{$pending}")->assertOk();
    }

    public function test_creating_an_employee_starts_their_department_checklist(): void
    {
        $department = Department::factory()->create();
        $this->actingAs($this->hr)->postJson('/api/v1/onboarding/templates', [
            'name' => 'Starter', 'is_active' => true,
            'tasks' => [['title' => 'Complete employee details', 'category' => 'hr', 'type' => 'profile', 'assignee_type' => 'employee', 'due_offset_days' => 1]],
        ])->assertCreated();
        $payload = fn (array $extra) => [
            'first_name' => 'Amina', 'last_name' => 'Otieno', 'employment_type' => 'permanent',
            'probation_status' => 'on_probation', 'department_id' => $department->id,
            'designation_id' => Designation::factory()->create()->id, 'joined_on' => '2026-03-09', ...$extra,
        ];

        $started = $this->postJson('/api/v1/employees', $payload([]))->assertCreated()->json('data.id');
        $onboarding = Onboarding::where('employee_id', $started)->firstOrFail();
        // Counted from the first day of work, which is still ahead.
        $this->assertSame('2026-03-09', $onboarding->started_on->format('Y-m-d'));

        $skipped = $this->postJson('/api/v1/employees', $payload(['first_name' => 'Ben', 'start_onboarding' => false]))
            ->assertCreated()->json('data.id');
        $this->assertFalse(Onboarding::where('employee_id', $skipped)->exists());
    }

    public function test_the_details_task_is_done_once_the_details_are_sent(): void
    {
        $this->actingAs($this->hr)->postJson('/api/v1/onboarding/templates', [
            'name' => 'Starter', 'is_active' => true,
            'tasks' => [['title' => 'Complete employee details', 'category' => 'hr', 'type' => 'profile', 'assignee_type' => 'employee', 'due_offset_days' => 1]],
        ])->assertCreated();
        $this->postJson('/api/v1/onboarding', [
            'employee_id' => $this->joiner->id, 'template_ids' => [\App\Models\OnboardingTemplate::latest('id')->value('id')], 'started_on' => '2026-03-02',
        ])->assertCreated();
        $task = OnboardingTask::where('type', 'profile')->firstOrFail();
        $url = "/api/v1/onboarding/tasks/{$task->id}";

        $this->actingAs($this->joinerUser)->patchJson($url, ['status' => 'completed'])->assertStatus(422)
            ->assertJsonFragment(['Still missing: date of birth, personal phone, address, emergency contact. Fill these in under My record, then try again.']);

        $this->postJson("/api/v1/employees/{$this->joiner->id}/change-requests", [
            'personal' => ['personal_phone' => '+254 700 000000'],
        ])->assertCreated();
        $this->patchJson($url, ['status' => 'completed'])->assertOk();
    }
}
