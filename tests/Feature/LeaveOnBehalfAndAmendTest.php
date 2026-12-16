<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\User;

/** HR applying for someone else, and HR changing the dates of someone's leave. */
class LeaveOnBehalfAndAmendTest extends LeaveTestCase
{
    private function onBehalf(string $start, string $end, array $extra = [], ?User $as = null)
    {
        return $this->apply($start, $end, ['employee_id' => $this->worker->id, ...$extra], $as ?? $this->hrUser);
    }

    private function amend(int $id, string $start, string $end, array $extra = [], ?User $as = null)
    {
        return $this->act($as ?? $this->hrUser, $id, 'amend', [
            'start_date' => $start, 'end_date' => $end, 'reason' => 'Dates corrected', ...$extra,
        ]);
    }

    public function test_hr_applies_on_behalf_with_the_notice_period_waived(): void
    {
        $this->policy(['min_notice_days' => 14]);

        // The employee cannot apply for tomorrow themselves.
        $this->apply('2026-03-03', '2026-03-05')->assertStatus(422);

        $id = $this->onBehalf('2026-03-03', '2026-03-05')->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.employee.id', $this->worker->id)
            ->assertJsonPath('data.applied_by', $this->hrUser->name)
            ->assertJsonPath('data.days', 3)
            ->json('data.id');

        $this->assertSame($this->hrUser->id, $this->application($id)->applied_by);
        $this->assertEquals(3, $this->balance()->pending);
        $this->assertContains('submitted', $this->workerUser->notifications()->get()->pluck('data.event')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.submitted', 'user_id' => $this->hrUser->id]);

        // Backdated sick leave reported afterwards is accepted too.
        $this->onBehalf('2026-02-23', '2026-02-24')->assertCreated();
        $this->assertLedgerMatches();
    }

    public function test_every_other_rule_still_applies_on_behalf(): void
    {
        $this->policy(['days_per_year' => 2]);

        $this->onBehalf('2026-03-03', '2026-03-06')->assertStatus(422)->assertJsonValidationErrors('application');
        $this->onBehalf('2026-03-03', '2026-03-04', ['submit' => '0'])->assertStatus(422);
        $this->assertDatabaseCount('leave_applications', 0);
    }

    public function test_only_holders_of_the_permission_apply_for_others(): void
    {
        $this->policy();

        $this->apply('2026-03-03', '2026-03-04', ['employee_id' => $this->boss->id], $this->workerUser)->assertForbidden();
        $this->apply('2026-03-03', '2026-03-04', ['employee_id' => $this->worker->id], $this->bossUser)->assertForbidden();
        $this->actingAs($this->workerUser)->postJson('/api/v1/leaves/preview', [
            'leave_type_id' => $this->annual->id, 'start_date' => '2026-03-03', 'end_date' => '2026-03-04',
            'employee_id' => $this->boss->id,
        ])->assertForbidden();

        // Naming yourself is an ordinary application.
        $this->apply('2026-03-03', '2026-03-04', ['employee_id' => $this->worker->id])->assertCreated()
            ->assertJsonPath('data.applied_by', null);
    }

    public function test_hr_preview_for_someone_else_uses_their_balance(): void
    {
        $this->policy(['min_notice_days' => 14]);

        $this->actingAs($this->hrUser)->postJson('/api/v1/leaves/preview', [
            'leave_type_id' => $this->annual->id, 'start_date' => '2026-03-03', 'end_date' => '2026-03-05',
            'employee_id' => $this->worker->id,
        ])->assertOk()->assertJsonPath('data.days', 3)->assertJsonPath('data.available', 20)
            ->assertJsonPath('data.problems', []);
    }

    public function test_whoever_entered_it_never_decides_it(): void
    {
        $this->policy();
        $otherHr = $this->userWithRole(RoleName::HrOfficer);
        $id = $this->onBehalf('2026-03-09', '2026-03-10')->assertCreated()->json('data.id');

        $this->act($this->bossUser, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'under_review');

        $this->act($this->hrUser, $id, 'approve')->assertForbidden();
        $waiting = $this->actingAs($this->hrUser)->getJson("/api/v1/leaves/{$id}")->assertOk()
            ->assertJsonPath('data.abilities.decide', false)->json('data.waiting_for');
        $this->assertSame([$otherHr->name], $waiting);
        $this->assertNotContains($id, $this->actingAs($this->hrUser)
            ->getJson('/api/v1/leaves?view=approvals')->json('data.*.id'));

        $this->act($otherHr, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertLedgerMatches();
    }

    public function test_whoever_entered_it_can_withdraw_it_until_decided(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->onBehalf('2026-03-09', '2026-03-10')->assertCreated()->json('data.id');

        $this->act($this->hrUser, $id, 'cancel', ['reason' => 'Entered for the wrong person'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals(0, $this->balance()->pending);

        $second = $this->onBehalf('2026-03-16', '2026-03-17')->assertCreated()->json('data.id');
        $this->act($this->bossUser, $second, 'approve')->assertOk();
        // Once approved, only an override holder cancels it.
        $this->act($this->hrUser, $second, 'cancel', ['reason' => 'Changed mind'])->assertStatus(422);
        $this->assertLedgerMatches();
    }

    public function test_hr_lengthens_pending_leave(): void
    {
        $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-10')->assertCreated()->json('data.id');

        $this->amend($id, '2026-03-09', '2026-03-13')->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.end_date', '2026-03-13')
            ->assertJsonPath('data.days', 5)
            ->assertJsonPath('data.amendment.by', $this->hrUser->name)
            ->assertJsonPath('data.amendment.reason', 'Dates corrected');

        $this->assertEquals(5, $this->balance()->pending);
        $this->assertContains('amended', $this->workerUser->notifications()->get()->pluck('data.event')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.amended', 'user_id' => $this->hrUser->id]);
        $this->assertLedgerMatches();
    }

    public function test_hr_shortens_approved_leave_including_past_leave(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-09', '2026-03-13')->assertCreated()->json('data.id');
        $this->act($this->bossUser, $id, 'approve')->assertOk();
        $this->travelTo('2026-03-20 09:00:00');

        // The employee came back a day early: one day returns to the balance.
        $this->amend($id, '2026-03-09', '2026-03-12', ['ends_midday' => true])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.days', 3.5)
            ->assertJsonPath('data.ends_midday', true);

        $this->assertEquals(3.5, $this->balance()->used);
        $this->assertEquals(16.5, $this->balance()->available());
        $this->assertLedgerMatches();
    }

    public function test_changed_dates_are_checked_against_the_rules(): void
    {
        $this->policy(['days_per_year' => 6]);
        $id = $this->apply('2026-03-09', '2026-03-10')->assertCreated()->json('data.id');
        $this->apply('2026-03-16', '2026-03-16')->assertCreated();

        // Its own two days count as available: 6 - 1 other = 5.
        $this->amend($id, '2026-03-09', '2026-03-13')->assertOk();
        $this->amend($id, '2026-03-02', '2026-03-13')->assertStatus(422);
        // Overlapping the other application.
        $this->amend($id, '2026-03-12', '2026-03-16')->assertStatus(422);
        // Another leave year.
        $this->amend($id, '2027-01-04', '2027-01-05')->assertStatus(422)->assertJsonValidationErrors('start_date');
        // Nothing changed.
        $this->amend($id, '2026-03-09', '2026-03-13')->assertStatus(422);

        $this->assertEquals(5, $this->application($id)->days);
        $this->assertLedgerMatches();
    }

    public function test_only_permitted_people_amend_and_never_their_own(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-09', '2026-03-10')->assertCreated()->json('data.id');

        $this->amend($id, '2026-03-09', '2026-03-11', as: $this->workerUser)->assertForbidden();
        $this->amend($id, '2026-03-09', '2026-03-11', as: $this->bossUser)->assertForbidden();

        $hrWithRecord = $this->userWithRole(RoleName::HrOfficer);
        $hrEmployee = Employee::factory()->create([
            'user_id' => $hrWithRecord->id, 'department_id' => $this->department->id,
            'joined_on' => '2024-01-01', 'manager_id' => $this->boss->id,
        ]);
        $own = $this->apply('2026-03-09', '2026-03-10', as: $hrWithRecord)->assertCreated()->json('data.id');
        $this->assertSame($hrEmployee->id, $this->application($own)->employee_id);
        $this->amend($own, '2026-03-09', '2026-03-11', as: $hrWithRecord)->assertForbidden();
    }

    public function test_hr_officers_can_list_people_to_apply_for(): void
    {
        $this->actingAs($this->hrUser)->getJson('/api/v1/employees/options')->assertOk()
            ->assertJsonFragment(['id' => $this->worker->id]);
        $this->actingAs($this->workerUser)->getJson('/api/v1/employees/options')->assertForbidden();
    }
}
