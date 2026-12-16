<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Contract;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeService;
use Tests\TestCase;

/** Today is 2 March 2026. */
class ContractTest extends TestCase
{
    private User $hr;

    private User $headUser;

    private User $bossUser;

    private User $workerUser;

    private Employee $head;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $department = Department::factory()->create();
        $this->headUser = $this->userWithRole(RoleName::DepartmentHead);
        $this->head = Employee::factory()->create(['user_id' => $this->headUser->id, 'department_id' => $department->id]);
        $department->update(['head_employee_id' => $this->head->id]);
        $this->bossUser = $this->userWithRole(RoleName::Supervisor);
        $boss = Employee::factory()->create(['user_id' => $this->bossUser->id, 'department_id' => $department->id]);
        $this->workerUser = $this->userWithRole(RoleName::Employee);
        $this->worker = Employee::factory()->create([
            'user_id' => $this->workerUser->id, 'department_id' => $department->id, 'manager_id' => $boss->id,
        ]);
    }

    private function draft(string $start = '2025-04-01', ?string $end = '2026-03-31', array $extra = []): int
    {
        return $this->actingAs($this->hr)->postJson("/api/v1/employees/{$this->worker->id}/contracts", [
            'contract_type' => 'contract', 'start_date' => $start, 'end_date' => $end, ...$extra,
        ])->assertCreated()->json('data.id');
    }

    private function act(User $user, int $id, string $action, array $body = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/contracts/{$id}/{$action}", $body);
    }

    private function active(string $start = '2025-04-01', ?string $end = '2026-03-31'): int
    {
        $id = $this->draft($start, $end, ['notice_period_days' => 30]);
        $this->act($this->hr, $id, 'activate')->assertOk();

        return $id;
    }

    private function dates(): array
    {
        $e = $this->worker->fresh();

        return [$e->contract_start_on?->format('Y-m-d'), $e->contract_end_on?->format('Y-m-d')];
    }

    public function test_a_contract_comes_into_force_and_updates_the_employee_record(): void
    {
        $id = $this->active();

        $this->getJson("/api/v1/contracts/{$id}")->assertOk()
            ->assertJsonPath('data.state', 'expiring')
            ->assertJsonPath('data.notice_due_on', '2026-03-01')
            ->assertJsonPath('data.history.1.event', 'activated');
        $this->assertSame(['2025-04-01', '2026-03-31'], $this->dates());
        $this->assertDatabaseHas('employment_histories', ['employee_id' => $this->worker->id, 'reason' => 'New contract in force']);
    }

    public function test_terms_in_force_may_not_overlap_and_signed_terms_are_frozen(): void
    {
        $id = $this->active();
        $other = $this->draft('2026-01-01', '2026-12-31');

        $this->act($this->hr, $other, 'activate')->assertStatus(422)->assertJsonValidationErrors('start_date');
        $this->putJson("/api/v1/contracts/{$id}", ['end_date' => '2030-01-01', 'notes' => 'Filed'])
            ->assertOk()->assertJsonPath('data.end_date', '2026-03-31')->assertJsonPath('data.notes', 'Filed');
        $this->act($this->hr, $id, 'activate')->assertStatus(422);
        $this->deleteJson("/api/v1/contracts/{$id}")->assertStatus(422);
        $this->deleteJson("/api/v1/contracts/{$other}")->assertOk();
    }

    public function test_the_employee_form_cannot_override_a_contract_record(): void
    {
        $this->active();
        $e = $this->worker->fresh();

        $this->actingAs($this->hr)->putJson("/api/v1/employees/{$e->id}", [
            'employee_number' => $e->employee_number, 'first_name' => $e->first_name, 'last_name' => $e->last_name,
            'employment_type' => 'permanent', 'probation_status' => 'not_applicable',
            'department_id' => $e->department_id, 'designation_id' => $e->designation_id,
            'manager_id' => $e->manager_id, 'joined_on' => '2025-01-06',
            'contract_start_on' => '2025-04-01', 'contract_end_on' => '2029-01-01',
        ])->assertStatus(422)->assertJsonValidationErrors('contract_end_on');
    }

    public function test_dates_entered_on_a_new_employee_become_a_contract_record(): void
    {
        $this->actingAs($this->hr)->postJson('/api/v1/employees', [
            'first_name' => 'New', 'last_name' => 'Person', 'employment_type' => 'contract',
            'probation_status' => 'not_applicable', 'joined_on' => '2026-03-02',
            'department_id' => Department::factory()->create()->id,
            'designation_id' => Designation::factory()->create()->id,
            'contract_start_on' => '2026-03-02', 'contract_end_on' => '2027-03-01',
        ])->assertCreated();

        $this->assertDatabaseHas('employee_contracts', ['status' => 'active', 'end_date' => '2027-03-01']);
    }

    public function test_the_head_recommends_hr_decides_and_a_renewal_follows_on(): void
    {
        $id = $this->active();

        $this->act($this->bossUser, $id, 'recommendation', ['choice' => 'renew'])->assertNotFound();
        $this->act($this->workerUser, $id, 'recommendation', ['choice' => 'renew'])->assertForbidden();
        $this->act($this->headUser, $id, 'recommendation', ['choice' => 'do_not_renew'])
            ->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->act($this->headUser, $id, 'recommendation', ['choice' => 'renew', 'comment' => 'Good work'])->assertOk();
        $this->act($this->headUser, $id, 'decision', ['choice' => 'renew'])->assertForbidden();

        $renewal = $this->act($this->hr, $id, 'decision', ['choice' => 'renew'])->assertOk()
            ->assertJsonPath('data.recommendation.by', $this->headUser->name)
            ->json('data.renewal_id');
        $this->getJson("/api/v1/contracts/{$renewal}")
            ->assertJsonPath('data.start_date', '2026-04-01')
            ->assertJsonPath('data.end_date', '2027-03-31')
            ->assertJsonPath('data.state', 'draft');

        $this->act($this->hr, $renewal, 'activate')->assertOk()->assertJsonPath('data.state', 'upcoming');
        // Nothing changes until the start date.
        $this->assertSame(['2025-04-01', '2026-03-31'], $this->dates());
        $this->act($this->hr, $id, 'decision', ['choice' => 'do_not_renew', 'comment' => 'x'])->assertStatus(422);

        $this->travelTo('2026-04-01 09:00:00');
        $this->artisan('contracts:activate-due')->assertSuccessful();

        $this->assertSame('renewed', Contract::findOrFail($id)->status);
        $this->assertSame('active', Contract::findOrFail($renewal)->status);
        $this->assertSame(['2026-04-01', '2027-03-31'], $this->dates());
    }

    public function test_deciding_not_to_renew_discards_the_draft_and_leaves_employment_alone(): void
    {
        $id = $this->active();
        $this->act($this->hr, $id, 'decision', ['choice' => 'renew']);
        $this->act($this->hr, $id, 'decision', ['choice' => 'do_not_renew', 'comment' => 'Project closed'])->assertOk();

        $this->assertSame(1, Contract::count());
        $this->travelTo('2026-05-01 09:00:00');
        $this->artisan('contracts:activate-due');
        $this->artisan('hr:expiry-alerts');

        // Overdue is flagged, never acted on automatically.
        $this->assertSame('active', $this->worker->fresh()->employment_status->value);
        $this->actingAs($this->hr)->getJson('/api/v1/contracts?state=overdue')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/contracts/summary')->assertJsonPath('data.overdue', 1);
        $this->getJson('/api/v1/dashboard')->assertJsonPath('data.organisation.contracts_overdue.0.id', $this->worker->id);

        $this->act($this->hr, $id, 'end', ['ended_on' => '2026-03-31', 'reason' => 'Ran out'])
            ->assertOk()->assertJsonPath('data.state', 'ended');
    }

    public function test_contracts_are_private_and_deliberations_are_hidden_from_the_person(): void
    {
        $id = $this->active();
        $this->act($this->headUser, $id, 'recommendation', ['choice' => 'renew', 'comment' => 'Private view']);
        $this->act($this->hr, $id, 'decision', ['choice' => 'do_not_renew', 'comment' => 'Confidential reason']);
        $draft = $this->draft('2027-01-01', '2027-12-31');

        $this->actingAs($this->workerUser)->getJson("/api/v1/contracts/{$id}")->assertOk()
            ->assertJsonPath('data.decision', null)->assertJsonMissingPath('data.history')
            ->assertJsonMissingPath('data.recommendation')->assertJsonPath('data.abilities.decide', false);
        $this->assertStringNotContainsString('do_not_renew', $this->getJson('/api/v1/contracts')->getContent());
        $this->getJson("/api/v1/contracts/{$draft}")->assertNotFound();
        $this->getJson('/api/v1/contracts/summary')->assertForbidden();

        foreach ([$this->bossUser, $this->userWithRole()] as $user) {
            $this->actingAs($user)->getJson("/api/v1/contracts/{$id}")->assertNotFound();
        }

        $this->actingAs($this->headUser)->getJson('/api/v1/contracts')->assertJsonPath('meta.total', 1);
        $this->actingAs($this->userWithRole(RoleName::HrOfficer))->getJson("/api/v1/contracts/{$id}")->assertOk();
        $this->act($this->userWithRole(RoleName::HrOfficer), $id, 'end', [])->assertForbidden();
    }

    public function test_nobody_manages_their_own_contract(): void
    {
        $id = $this->active();
        $this->worker->forceFill(['user_id' => $this->hr->id])->save();
        $hr = $this->hr->fresh();

        $this->act($hr, $id, 'decision', ['choice' => 'renew'])->assertForbidden();
        $this->actingAs($hr)->postJson("/api/v1/employees/{$this->worker->id}/contracts", [])->assertForbidden();
    }

    public function test_leaving_ends_the_contract_and_discards_drafts(): void
    {
        $id = $this->active();
        $this->draft('2026-04-01', '2027-03-31');

        $this->actingAs($this->hr)->patchJson("/api/v1/employees/{$this->worker->id}/status", [
            'employment_status' => 'resigned', 'effective_on' => '2026-03-01', 'reason' => 'Left',
        ])->assertOk();

        $this->assertSame(1, Contract::count());
        $this->assertSame(['ended', '2026-03-01'], [
            Contract::findOrFail($id)->status, Contract::findOrFail($id)->ended_on->format('Y-m-d'),
        ]);
    }

    public function test_warnings_reach_hr_head_manager_and_the_person(): void
    {
        $id = $this->active();
        $this->worker->forceFill(['probation_status' => 'on_probation', 'probation_end_on' => '2026-04-15'])->save();
        $before = fn (User $u) => $u->notifications()->count();
        $workerStart = $before($this->workerUser);

        $this->artisan('hr:expiry-alerts')->expectsOutputToContain('Warnings sent: 2');
        $this->artisan('hr:expiry-alerts')->expectsOutputToContain('Warnings sent: 0');

        foreach ([$this->hr, $this->headUser, $this->bossUser] as $user) {
            $titles = $user->notifications()->get()->pluck('data.title');
            $this->assertTrue($titles->contains('Contract ending') && $titles->contains('Probation ending'));
        }

        $this->assertSame($workerStart + 1, $before($this->workerUser));
        $this->assertSame('/contracts/'.\App\Models\Contract::referenceFor($id), $this->headUser->notifications()->get()
            ->firstWhere('data.title', 'Contract ending')->data['link']);

        $this->travelTo('2026-04-02 09:00:00');
        $this->artisan('hr:expiry-alerts');
        $this->assertSame(1, $this->hr->notifications()->get()->where('data.title', 'Contract overdue')->count());
    }

    public function test_only_the_employees_documents_can_be_attached_and_the_report_is_scoped(): void
    {
        $this->actingAs($this->hr)->postJson("/api/v1/employees/{$this->worker->id}/contracts", [
            'contract_type' => 'contract', 'start_date' => '2026-01-01', 'employee_document_id' => 999999,
        ])->assertStatus(422)->assertJsonValidationErrors('employee_document_id');

        $this->active();
        $this->actingAs($this->headUser)->getJson('/api/v1/reports/contracts?status=expiring')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($this->bossUser)->getJson('/api/v1/reports/contracts')->assertForbidden();
    }

    public function test_an_ended_contract_stays_ended_and_moves_the_end_date(): void
    {
        $id = $this->active('2025-04-01', '2026-12-31');
        $this->act($this->hr, $id, 'end', ['ended_on' => '2026-02-27', 'reason' => 'Project closed'])->assertOk();
        $this->assertSame(['2025-04-01', '2026-02-27'], $this->dates());

        // An unrelated change to the record must not bring the contract back.
        app(EmployeeService::class)->update($this->hr, $this->worker->fresh(), ['work_location' => 'Mombasa'], '2026-03-02', null);

        $this->assertSame(1, Contract::where('employee_id', $this->worker->id)->count());
        $this->assertSame('ended', Contract::findOrFail($id)->status);
    }
}
