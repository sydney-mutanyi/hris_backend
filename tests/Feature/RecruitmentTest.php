<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\JobApplication;
use App\Models\OnboardingTemplate;
use App\Models\User;
use Database\Seeders\OnboardingTemplateSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RecruitmentTest extends TestCase
{
    private User $hr;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        Storage::fake('local');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->department = Department::factory()->create();
        $this->actingAs($this->hr);
    }

    private function vacancy(bool $open = true): int
    {
        $id = $this->postJson('/api/v1/recruitment/vacancies', [
            'title' => 'Developer', 'department_id' => $this->department->id, 'description' => 'Build things',
            'positions' => 1, 'employment_type' => 'permanent',
        ])->assertCreated()->json('data.id');

        if ($open) {
            foreach (['published', 'applications_open'] as $status) {
                $this->patchJson("/api/v1/recruitment/vacancies/{$id}/status", ['status' => $status])->assertOk();
            }
        }

        return $id;
    }

    private function applicant(int $vacancy, string $email = 'sam@example.com')
    {
        return $this->actingAs($this->hr)->postJson("/api/v1/recruitment/vacancies/{$vacancy}/applications", [
            'first_name' => 'Sam', 'last_name' => 'Applicant', 'email' => $email, 'applied_on' => '2026-03-02',
        ]);
    }

    private function move(int $id, string $status)
    {
        return $this->actingAs($this->hr)->patchJson("/api/v1/recruitment/applications/{$id}/status", ['status' => $status]);
    }

    public function test_vacancy_status_follows_the_allowed_order(): void
    {
        $id = $this->vacancy(open: false);

        $this->applicant($id)->assertStatus(422);
        $this->patchJson("/api/v1/recruitment/vacancies/{$id}/status", ['status' => 'applications_open'])->assertStatus(422);
        $this->patchJson("/api/v1/recruitment/vacancies/{$id}/status", ['status' => 'published'])->assertOk();
    }

    public function test_an_applicant_applies_once_and_progresses_by_stage(): void
    {
        $vacancy = $this->vacancy();
        $id = $this->applicant($vacancy, ' Sam@Example.com ')->assertCreated()
            ->assertJsonPath('data.status', 'submitted')->json('data.id');
        $this->applicant($vacancy)->assertStatus(422)->assertJsonValidationErrors('email');

        $this->move($id, 'selected')->assertStatus(422);
        $this->move($id, 'under_review')->assertOk();
        $this->move($id, 'shortlisted')->assertOk()->assertJsonCount(3, 'data.history');
        $this->assertSame(1, Candidate::count());
        $this->assertStringNotContainsString('sam@example.com', AuditLog::all()->toJson());

        $this->getJson('/api/v1/recruitment/summary')->assertJsonPath('data.active_vacancies', 1)
            ->assertJsonPath('data.applications.2.total', 1);
    }

    public function test_interviews_and_feedback_are_limited_to_the_panel(): void
    {
        $id = $this->applicant($this->vacancy())->json('data.id');
        $panelist = $this->userWithRole(RoleName::Supervisor);
        $other = $this->userWithRole(RoleName::Employee);
        $body = ['scheduled_at' => '2026-03-09T09:00:00+03:00', 'duration_minutes' => 60, 'panelists' => [$panelist->id]];

        $this->actingAs($this->hr)->postJson("/api/v1/recruitment/applications/{$id}/interviews", $body)->assertStatus(422);
        $this->move($id, 'under_review');
        $this->move($id, 'shortlisted');
        $interview = $this->postJson("/api/v1/recruitment/applications/{$id}/interviews", $body)->assertCreated()
            ->assertJsonPath('data.status', 'interview_scheduled')
            ->assertJsonPath('data.interviews.0.scheduled_at', '2026-03-09T06:00:00+00:00')
            ->json('data.interviews.0.id');
        $candidate = Candidate::firstOrFail();
        $document = $this->post("/api/v1/recruitment/candidates/{$candidate->id}/documents", [
            'title' => 'CV', 'file' => UploadedFile::fake()->createWithContent('cv.pdf', '%PDF-1.4'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $download = "/api/v1/recruitment/candidates/{$candidate->id}/documents/{$document}/download";
        $url = "/api/v1/recruitment/interviews/{$interview}";

        $this->assertSame(1, $panelist->notifications()->count());
        $this->actingAs($panelist)->getJson($url)->assertOk()->assertJsonPath('data.application_id', null);
        $this->getJson('/api/v1/recruitment/interviews')->assertJsonPath('meta.total', 1);
        $this->get($download)->assertOk()->assertDownload('cv.pdf');
        $this->getJson("/api/v1/recruitment/applications/{$id}")->assertForbidden();
        $this->getJson('/api/v1/recruitment/applications')->assertForbidden();
        $this->putJson("{$url}/feedback", ['rating' => 4, 'recommendation' => 'hire'])->assertOk();
        $this->putJson("{$url}/feedback", ['rating' => 5, 'recommendation' => 'hire'])->assertOk()
            ->assertJsonPath('data.my_feedback.rating', 5);
        $this->assertDatabaseCount('interview_feedback', 1);

        $this->actingAs($other)->getJson($url)->assertNotFound();
        $this->getJson($download)->assertForbidden();
        $this->putJson("{$url}/feedback", ['rating' => 1, 'recommendation' => 'reject'])->assertForbidden();
        $this->actingAs($this->superAdmin())->getJson("/api/v1/recruitment/applications/{$id}")->assertForbidden();
    }

    public function test_a_selected_applicant_becomes_an_employee_with_onboarding(): void
    {
        $this->seed(OnboardingTemplateSeeder::class);
        $id = $this->applicant($this->vacancy())->json('data.id');
        $body = [
            'department_id' => $this->department->id, 'designation_id' => Designation::factory()->create()->id,
            'employment_type' => 'permanent', 'probation_status' => 'on_probation', 'joined_on' => '2026-04-01',
            'account_email' => 'sam.work@example.com',
            'template_ids' => [OnboardingTemplate::firstOrFail()->id],
        ];

        $this->actingAs($this->hr)->postJson("/api/v1/recruitment/applications/{$id}/hire", $body)->assertStatus(422);
        $this->move($id, 'under_review');
        $this->move($id, 'shortlisted');
        $this->move($id, 'selected');
        $this->actingAs($this->userWithRole(RoleName::HrOfficer))
            ->postJson("/api/v1/recruitment/applications/{$id}/hire", $body)->assertForbidden();

        $this->actingAs($this->hr)->postJson("/api/v1/recruitment/applications/{$id}/hire", $body)->assertCreated();
        $employee = Employee::findOrFail(JobApplication::findOrFail($id)->employee_id);

        $this->assertSame('Sam', $employee->first_name);
        $this->assertSame('sam@example.com', $employee->personal_email);
        $this->assertNotNull($employee->user_id);
        $this->assertDatabaseCount('employee_onboarding_tasks', 8);
        $this->postJson("/api/v1/recruitment/applications/{$id}/hire", $body)->assertStatus(422);
        $this->move($id, 'rejected')->assertStatus(422);
        $this->deleteJson('/api/v1/recruitment/candidates/'.Candidate::firstOrFail()->id)->assertStatus(422);
    }

    public function test_an_applicants_personal_data_can_be_erased(): void
    {
        $id = $this->applicant($this->vacancy())->json('data.id');
        $candidate = Candidate::firstOrFail();
        $this->post("/api/v1/recruitment/candidates/{$candidate->id}/documents", [
            'title' => 'CV', 'file' => UploadedFile::fake()->createWithContent('cv.pdf', '%PDF-1.4'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->deleteJson("/api/v1/recruitment/candidates/{$candidate->id}")->assertOk();

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame('Erased', $candidate->fresh()->first_name);
        $this->getJson("/api/v1/recruitment/applications/{$id}")->assertJsonPath('data.candidate.erased', true);
    }

    public function test_an_erased_applicant_cannot_be_progressed(): void
    {
        $id = $this->applicant($this->vacancy())->json('data.id');
        $this->move($id, 'under_review');
        $this->move($id, 'shortlisted');
        $candidate = Candidate::firstOrFail();
        $this->deleteJson("/api/v1/recruitment/candidates/{$candidate->id}")->assertOk();

        $this->getJson("/api/v1/recruitment/applications/{$id}")
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.next_statuses', [])
            ->assertJsonPath('data.can_schedule', false);
        $this->move($id, 'under_review')->assertStatus(422);
        $this->postJson("/api/v1/recruitment/applications/{$id}/interviews", [
            'scheduled_at' => '2026-03-09T09:00:00+03:00', 'duration_minutes' => 60, 'panelists' => [$this->hr->id],
        ])->assertStatus(422);
        $this->deleteJson("/api/v1/recruitment/candidates/{$candidate->id}")->assertNotFound();
    }

    public function test_only_recruitment_staff_reach_recruitment(): void
    {
        foreach ([RoleName::Employee, RoleName::DepartmentHead, RoleName::Supervisor, RoleName::SuperAdministrator] as $role) {
            $this->actingAs($this->userWithRole($role));
            foreach (['summary', 'vacancies', 'applications', 'panel-options'] as $path) {
                $this->getJson("/api/v1/recruitment/{$path}")->assertForbidden();
            }
            $this->postJson('/api/v1/recruitment/vacancies', [])->assertForbidden();
        }
    }
}
