<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\CaseEntry;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

/** Disciplinary cases and grievances: who sees what, and the order of steps. */
class CaseTest extends TestCase
{
    private User $hr;

    private User $bossUser;

    private Employee $boss;

    private User $workerUser;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        Storage::fake('local');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        [$this->bossUser, $this->boss] = $this->staff(RoleName::Supervisor);
        [$this->workerUser, $this->worker] = $this->staff(RoleName::Employee, ['manager_id' => $this->boss->id]);
    }

    /** @return array{0: User, 1: Employee} */
    private function staff(RoleName $role, array $attributes = []): array
    {
        $user = $this->userWithRole($role);

        return [$user, Employee::factory()->create(['user_id' => $user->id, ...$attributes])];
    }

    private function open(array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->hr)->postJson('/api/v1/cases', [
            'type' => 'disciplinary', 'employee_id' => $this->worker->id,
            'title' => 'Fuel card misuse', 'details' => 'Receipts do not match the vehicle log.', ...$extra,
        ]);
    }

    private function step(int $id, string $action, array $body = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->hr)->postJson("/api/v1/cases/{$id}/{$action}", $body);
    }

    private function show(int $id, User $as)
    {
        return $this->actingAs($as)->getJson("/api/v1/cases/{$id}");
    }

    public function test_only_hr_administrators_have_access_by_default(): void
    {
        $this->open()->assertCreated();

        foreach ([RoleName::HrOfficer, RoleName::SuperAdministrator, RoleName::DepartmentHead, RoleName::Employee] as $role) {
            $user = $this->userWithRole($role);
            $this->actingAs($user)->getJson('/api/v1/cases')->assertForbidden();
            $this->open(as: $user)->assertForbidden();
        }
    }

    public function test_a_manager_reports_an_incident_and_then_sees_nothing_of_it(): void
    {
        $this->actingAs($this->bossUser)->post('/api/v1/cases/reports', [
            'employee_id' => $this->worker->id, 'title' => 'Late again', 'details' => 'Third time this month.',
            'incident_on' => '2026-03-02',
            'attachment' => UploadedFile::fake()->createWithContent('roster.pdf', '%PDF-1.4'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data', null);

        $case = EmployeeCase::sole();
        $this->assertSame('reported', $case->status);
        $this->show($case->id, $this->bossUser)->assertNotFound();
        $this->show($case->id, $this->workerUser)->assertNotFound();
        $this->assertSame(1, $this->hr->notifications()->count());

        // Not about someone outside their team, nor themselves.
        [, $stranger] = $this->staff(RoleName::Employee);
        $this->actingAs($this->bossUser)->postJson('/api/v1/cases/reports', [
            'employee_id' => $stranger->id, 'title' => 'x', 'details' => 'y',
        ])->assertNotFound();
        $this->actingAs($this->workerUser)->postJson('/api/v1/cases/reports', [
            'employee_id' => $this->boss->id, 'title' => 'x', 'details' => 'y',
        ])->assertForbidden();

        $this->step($case->id, 'open')->assertOk()->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.reported_by', $this->bossUser->name);
    }

    public function test_a_disciplinary_case_runs_from_notice_to_appeal(): void
    {
        $id = $this->open()->assertCreated()->assertJsonPath('data.employee_sees', false)->json('data.id');

        // Invisible to the employee until a notice is issued, and no shortcuts.
        $this->show($id, $this->workerUser)->assertNotFound();
        $this->actingAs($this->workerUser)->getJson('/api/v1/cases?view=mine')->assertOk()->assertJsonCount(0, 'data');
        $this->step($id, 'hearing', ['hearing_at' => '2026-03-10T10:00'])->assertStatus(422);
        $this->step($id, 'decision', ['outcome' => 'no_action', 'outcome_text' => 'x'])->assertStatus(422);
        $this->step($id, 'entries', ['body' => 'Spoke to the fleet manager.'])->assertCreated();

        $this->step($id, 'notice', [
            'notice_text' => 'You are alleged to have misused the fuel card on 3 occasions.', 'response_due_on' => '2026-03-06',
        ])->assertOk()->assertJsonPath('data.status', 'notice_issued');

        $seen = $this->show($id, $this->workerUser)->assertOk()
            ->assertJsonPath('data.notice_text', 'You are alleged to have misused the fuel card on 3 occasions.')
            ->assertJsonPath('data.title', null)
            ->assertJsonMissingPath('data.details')
            ->assertJsonPath('data.abilities.respond', true)
            ->json('data.entries');
        $this->assertNotContains('Spoke to the fleet manager.', array_column($seen, 'body'));
        $this->assertContains('Update from HR', $this->workerUser->notifications()->get()->pluck('data.title')->all());

        $this->step($id, 'entries', ['body' => 'The card was used for the generator.'], $this->workerUser)->assertCreated();
        $this->step($id, 'hearing', ['hearing_at' => '2026-03-10T10:00', 'hearing_location' => 'Board room'])->assertOk();

        $this->step($id, 'decision', ['outcome' => 'written_warning', 'outcome_text' => 'Warning issued.'])
            ->assertStatus(422)->assertJsonValidationErrors('warning_expires_on');
        $this->step($id, 'decision', ['outcome' => 'upheld', 'outcome_text' => 'x'])->assertStatus(422);
        $this->step($id, 'decision', [
            'outcome' => 'written_warning', 'outcome_text' => 'Warning issued.', 'warning_expires_on' => '2027-03-10',
        ])->assertOk()->assertJsonPath('data.status', 'decided');

        $this->show($id, $this->workerUser)->assertJsonPath('data.outcome', 'written_warning')
            ->assertJsonPath('data.abilities.appeal', true);
        $this->step($id, 'appeal', ['appeal_text' => 'The generator log proves it.'], $this->workerUser)
            ->assertOk()->assertJsonPath('data.status', 'appealed');
        $this->step($id, 'appeal', ['appeal_text' => 'Again'], $this->workerUser)->assertStatus(422);

        $this->step($id, 'appeal-decision', ['appeal_outcome' => 'overturned', 'appeal_outcome_text' => 'Log checked.'])
            ->assertOk()->assertJsonPath('data.status', 'closed');
        $this->actingAs($this->hr)->getJson('/api/v1/cases?active_warnings=1')->assertJsonCount(0, 'data');
    }

    public function test_text_is_encrypted_and_kept_out_of_the_audit_log(): void
    {
        $id = $this->open()->json('data.id');
        $this->show($id, $this->hr)->assertOk();

        $raw = DB::table('employee_cases')->find($id);
        $this->assertStringNotContainsString('Fuel card', $raw->title);
        $this->assertStringNotContainsString('Receipts', $raw->details);
        $this->assertDatabaseHas('audit_logs', ['action' => 'case.viewed', 'user_id' => $this->hr->id]);
        $this->assertStringNotContainsString('Fuel card',
            DB::table('audit_logs')->get()->map(fn ($r) => $r->old_values.$r->new_values)->implode(''));
    }

    public function test_history_cannot_be_changed_or_removed(): void
    {
        $id = $this->open()->json('data.id');
        $entry = CaseEntry::where('employee_case_id', $id)->firstOrFail();

        $this->expectException(LogicException::class);
        $entry->update(['body' => 'Rewritten']);
    }

    public function test_grievances_stay_with_hr_and_never_reach_the_people_involved(): void
    {
        [$hrInvolvedUser, $hrInvolved] = $this->staff(RoleName::HrAdministrator);

        $id = $this->open([
            'type' => 'grievance', 'respondent_employee_id' => $hrInvolved->id,
            'title' => 'Unfair rota', 'details' => 'Always given weekend shifts.',
        ])->assertCreated()->assertJsonPath('data.respondent.id', $hrInvolved->id)->json('data.id');

        $this->show($id, $this->workerUser)->assertNotFound();
        $this->show($id, $hrInvolvedUser)->assertNotFound();
        $this->assertNotContains($id, $this->actingAs($hrInvolvedUser)->getJson('/api/v1/cases')->json('data.*.id'));

        // A grievance has no notice and is decided with its own outcomes.
        $this->step($id, 'notice', ['notice_text' => 'x'])->assertStatus(422);
        $this->step($id, 'decision', ['outcome' => 'partly_upheld', 'outcome_text' => 'Rota changed.'])->assertOk();
        $this->show($id, $this->workerUser)->assertNotFound();
        $this->step($id, 'close')->assertOk()->assertJsonPath('data.status', 'closed');

        $this->open(['type' => 'disciplinary', 'respondent_employee_id' => $hrInvolved->id])->assertStatus(422);
    }

    public function test_an_hr_administrator_never_handles_a_case_about_themselves(): void
    {
        [$hrSubjectUser, $hrSubject] = $this->staff(RoleName::HrAdministrator);
        $id = $this->open(['employee_id' => $hrSubject->id])->assertCreated()->json('data.id');

        $this->show($id, $hrSubjectUser)->assertNotFound();
        $this->step($id, 'notice', ['notice_text' => 'x'], $hrSubjectUser)->assertNotFound();
        $this->open(['employee_id' => $hrSubject->id], $hrSubjectUser)->assertForbidden();

        // Once given notice, they see it as any employee would.
        $this->step($id, 'notice', ['notice_text' => 'Allegation'])->assertOk();
        $this->show($id, $hrSubjectUser)->assertOk()->assertJsonPath('data.abilities.manage', false)
            ->assertJsonPath('data.title', null);
    }

    public function test_a_lapsing_warning_is_flagged_to_hr_on_the_day(): void
    {
        $id = $this->open()->json('data.id');
        $this->step($id, 'notice', ['notice_text' => 'Allegation'])->assertOk();
        $this->step($id, 'decision', [
            'outcome' => 'verbal_warning', 'outcome_text' => 'Verbal warning.', 'warning_expires_on' => '2026-06-01',
        ])->assertOk();
        $this->actingAs($this->hr)->getJson('/api/v1/cases?active_warnings=1')->assertJsonCount(1, 'data');

        $this->travelTo('2026-06-01 07:00:00');
        $this->artisan('hr:expiry-alerts')->assertSuccessful();
        $this->assertContains('Warning lapses today', $this->hr->notifications()->get()->pluck('data.title')->all());
        $this->assertNotContains('Warning lapses today', $this->workerUser->notifications()->get()->pluck('data.title')->all());
    }

    public function test_dismissal_closes_a_report_without_the_employee_knowing(): void
    {
        $this->actingAs($this->bossUser)->postJson('/api/v1/cases/reports', [
            'employee_id' => $this->worker->id, 'title' => 'x', 'details' => 'y',
        ])->assertCreated();
        $id = EmployeeCase::sole()->id;

        $this->step($id, 'dismiss')->assertStatus(422);
        $this->step($id, 'dismiss', ['reason' => 'No evidence'])->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->assertSame(0, $this->workerUser->notifications()->count());
    }
}
