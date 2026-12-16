<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\LeaveTransaction;
use App\Models\PublicHoliday;
use App\Models\SystemSetting;

class LeaveRulesTest extends LeaveTestCase
{
    private function preview(string $start, string $end)
    {
        return $this->actingAs($this->workerUser)->postJson('/api/v1/leaves/preview', [
            'leave_type_id' => $this->annual->id, 'start_date' => $start, 'end_date' => $end,
        ])->assertOk();
    }

    public function test_days_follow_the_working_week_and_holidays(): void
    {
        $this->policy();
        PublicHoliday::create(['name' => 'Holiday', 'date' => '2026-03-10']);
        PublicHoliday::create(['name' => 'Yearly', 'date' => '2020-03-11', 'is_recurring' => true]);

        // Monday to Sunday: five weekdays less two holidays.
        $this->preview('2026-03-09', '2026-03-15')->assertJsonPath('data.days', 3);

        SystemSetting::write('leave.working_days', [1, 2, 3, 4, 5, 6]);
        $this->preview('2026-03-09', '2026-03-15')->assertJsonPath('data.days', 4);

        // A preview leaves no trace.
        $this->assertDatabaseCount('leave_balances', 0);
        $this->assertDatabaseCount('leave_transactions', 0);
    }

    public function test_a_policy_may_count_calendar_days(): void
    {
        $this->policy(['counts_non_working_days' => true, 'counts_holidays' => true]);
        PublicHoliday::create(['name' => 'Holiday', 'date' => '2026-03-10']);

        $this->preview('2026-03-09', '2026-03-15')->assertJsonPath('data.days', 7);
    }

    public function test_invalid_dates_and_limits_are_refused(): void
    {
        $this->policy(['days_per_year' => 5, 'min_notice_days' => 3, 'max_consecutive_days' => 4]);

        $this->apply('2026-03-13', '2026-03-09')->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->apply('2026-03-14', '2026-03-15')->assertStatus(422); // weekend only
        $this->apply('2026-03-03', '2026-03-03')->assertStatus(422); // short notice
        $this->apply('2026-03-09', '2026-03-13')->assertStatus(422); // too long
        $this->apply('2026-12-31', '2027-01-04')->assertStatus(422); // crosses years
        $this->apply('2026-03-09', '2026-03-12')->assertCreated();
        $this->apply('2026-04-06', '2026-04-07')->assertStatus(422); // only one day left
        $this->apply('2026-04-06', '2026-04-06')->assertCreated();
        $this->assertEquals(0, $this->balance()->available());
        $this->assertLedgerMatches();
    }

    public function test_overlapping_applications_are_refused(): void
    {
        $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-11')->json('data.id');

        $this->apply('2026-03-11', '2026-03-12')->assertStatus(422);
        $this->apply('2026-03-01', '2026-03-20')->assertStatus(422);
        $this->apply('2026-03-12', '2026-03-12')->assertCreated();

        $this->act($this->workerUser, $id, 'cancel', ['reason' => 'x'])->assertOk();
        $this->apply('2026-03-09', '2026-03-09')->assertCreated();
    }

    public function test_leave_cannot_be_taken_without_a_covering_policy(): void
    {
        $this->apply('2026-03-09', '2026-03-09')->assertStatus(422);
        $this->policy(['employment_type' => 'intern']);
        $this->apply('2026-03-09', '2026-03-09')->assertStatus(422);
        $this->policy(['min_service_months' => 60, 'employment_type' => 'permanent']);
        $this->apply('2026-03-09', '2026-03-09')->assertStatus(422);
    }

    public function test_the_most_specific_policy_wins(): void
    {
        $this->policy(['days_per_year' => 10]);
        $this->policy(['days_per_year' => 25, 'employment_type' => 'permanent']);

        $this->preview('2026-03-09', '2026-03-09')->assertJsonPath('data.available', 25);
    }

    public function test_unlimited_leave_is_tracked_without_a_ceiling(): void
    {
        $this->policy(['days_per_year' => null], ['supervisor']);

        $id = $this->apply('2026-03-09', '2026-05-29')->assertCreated()->json('data.id');
        $this->act($this->bossUser, $id, 'approve')->assertOk();
        $this->assertSame(60.0, $this->balance()->used);
        $this->assertFalse($this->balance()->is_limited);
    }

    public function test_policy_changes_leave_waiting_applications_alone(): void
    {
        $policy = $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-09')->json('data.id');
        $policy->steps()->delete();
        $policy->steps()->create(['sequence' => 1, 'approver_type' => 'hr']);

        $this->act($this->bossUser, $id, 'approve')->assertOk()->assertJsonPath('data.status', 'under_review');
    }

    public function test_entitlement_follows_proration_and_monthly_accrual(): void
    {
        $this->policy(['days_per_year' => 24, 'accrual_method' => 'monthly']);
        $balances = fn () => $this->actingAs($this->workerUser)->getJson('/api/v1/leave-balances')->assertOk();

        $balances()->assertJsonPath('data.balances.0.entitled', 4); // January and February
        $this->travelTo('2026-04-01 09:00:00');
        $balances()->assertJsonPath('data.balances.0.entitled', 6);
        $balances();
        $this->assertSame(2, LeaveTransaction::count());
        $this->assertLedgerMatches();

        $this->annual->policies()->firstOrFail()->update(['accrual_method' => 'upfront', 'prorate_first_year' => true]);
        $this->worker->update(['joined_on' => '2026-07-01']);
        // Seen after joining; a fresh user, as each real request has.
        $this->travelTo('2026-07-15 09:00:00');
        $this->workerUser = $this->workerUser->fresh();
        $balances()->assertJsonPath('data.balances.0.entitled', 12);
        $this->assertLedgerMatches();
    }

    public function test_carry_over_is_capped_and_posted_once_the_year_starts(): void
    {
        $this->policy(['days_per_year' => 20, 'carry_over_max' => 5]);
        $get = fn (int $year) => $this->actingAs($this->workerUser)
            ->getJson("/api/v1/leave-balances?year={$year}")->assertOk();

        $get(2026);
        $get(2027)->assertJsonPath('data.balances.0.carried_over', 0);

        $this->travelTo('2027-01-04 09:00:00');
        $this->artisan('leave:sync-balances')->assertSuccessful();
        $this->artisan('leave:sync-balances')->assertSuccessful();

        $get(2027)->assertJsonPath('data.balances.0.carried_over', 5)->assertJsonPath('data.balances.0.available', 25);
        $this->assertLedgerMatches();
    }

    public function test_only_authorised_people_adjust_balances_and_never_their_own(): void
    {
        $this->policy();
        $body = [
            'employee_id' => $this->worker->id, 'leave_type_id' => $this->annual->id,
            'year' => 2026, 'days' => 3, 'reason' => 'Worked a holiday',
        ];

        foreach ([$this->workerUser, $this->bossUser, $this->headUser] as $user) {
            $this->actingAs($user)->postJson('/api/v1/leave-balances/adjustments', $body)->assertForbidden();
        }

        $this->actingAs($this->hrUser)->postJson('/api/v1/leave-balances/adjustments', $body)
            ->assertOk()->assertJsonPath('data.available', 23);
        $this->postJson('/api/v1/leave-balances/adjustments', [...$body, 'days' => -30])->assertStatus(422);
        $this->postJson('/api/v1/leave-balances/adjustments', [...$body, 'reason' => ''])->assertStatus(422);

        $own = Employee::factory()->create(['user_id' => $this->hrUser->id]);
        $this->postJson('/api/v1/leave-balances/adjustments', [...$body, 'employee_id' => $own->id])->assertForbidden();

        $this->getJson("/api/v1/leave-balances/{$this->balance()->id}/transactions")
            ->assertJsonPath('data.0.type', 'adjustment')
            ->assertJsonPath('data.0.created_by', $this->hrUser->name);
        $this->assertLedgerMatches();

        $this->expectException(\LogicException::class);
        LeaveTransaction::firstOrFail()->update(['days' => 99]);
    }

    public function test_reports_respect_scope_and_use_real_records(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-09', '2026-03-10')->json('data.id');
        $this->act($this->bossUser, $id, 'approve');
        [$stranger] = $this->staff(RoleName::Employee);
        $this->actingAs($stranger)->getJson('/api/v1/leave-balances');

        $this->actingAs($this->hrUser)->getJson('/api/v1/leave-reports/balances')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/leave-reports/summary')->assertOk()
            ->assertJsonPath('data.utilisation.0.used', 2)
            ->assertJsonPath('data.utilisation.0.allocated', 40)
            ->assertJsonPath('data.upcoming.0.id', $id);

        // The supervisor sees only the person who reports to them.
        $this->actingAs($this->bossUser)->getJson('/api/v1/leave-reports/balances')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/leave-reports/summary')->assertJsonPath('data.utilisation.0.allocated', 20);
    }

    public function test_setup_is_restricted_and_validated(): void
    {
        $policy = [
            'leave_type_id' => $this->annual->id, 'days_per_year' => 21, 'accrual_method' => 'upfront',
            'prorate_first_year' => false, 'carry_over_max' => 0, 'min_service_months' => 0, 'min_notice_days' => 0,
            'counts_non_working_days' => false, 'counts_holidays' => false,
            'effective_from' => '2026-01-01', 'steps' => ['supervisor', 'hr'],
        ];
        $type = ['name' => 'Study', 'code' => 'study', 'is_paid' => true, 'requires_attachment' => false, 'is_active' => true];
        $holiday = ['name' => 'New year', 'date' => '2026-01-01', 'is_recurring' => true];
        $settings = ['working_days' => [1, 2, 3], 'year_start_month' => 1];

        $this->actingAs($this->hrUser);
        $this->postJson('/api/v1/leave-types', $type)->assertForbidden();
        $this->postJson('/api/v1/leave-policies', $policy)->assertForbidden();
        $this->postJson('/api/v1/public-holidays', $holiday)->assertForbidden();
        $this->putJson('/api/v1/leave-settings', $settings)->assertForbidden();

        $this->actingAs($this->userWithRole(RoleName::HrAdministrator));
        $typeId = $this->postJson('/api/v1/leave-types', $type)->assertCreated()->assertJsonPath('data.code', 'STUDY')->json('data.id');
        $this->putJson("/api/v1/leave-types/{$typeId}", [...$type, 'name' => 'Study leave'])->assertOk();

        $policyId = $this->postJson('/api/v1/leave-policies', $policy)->assertCreated()
            ->assertJsonPath('data.steps', ['supervisor', 'hr'])->json('data.id');
        $this->postJson('/api/v1/leave-policies', $policy)->assertStatus(422)->assertJsonValidationErrors('effective_from');
        $this->postJson('/api/v1/leave-policies', [...$policy, 'employment_type' => 'intern'])->assertCreated();
        $this->putJson("/api/v1/leave-policies/{$policyId}", [...$policy, 'effective_to' => '2026-12-31'])->assertOk();
        $this->postJson('/api/v1/leave-policies', [...$policy, 'effective_from' => '2027-01-01'])->assertCreated();
        $this->postJson('/api/v1/leave-policies', [...$policy, 'steps' => []])->assertStatus(422);

        $holidayId = $this->postJson('/api/v1/public-holidays', $holiday)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/public-holidays', $holiday)->assertStatus(422);
        $this->deleteJson("/api/v1/public-holidays/{$holidayId}")->assertOk();

        $this->putJson('/api/v1/leave-settings', $settings)->assertOk()->assertJsonPath('data.working_days', [1, 2, 3]);
        $this->actingAs($this->workerUser)->getJson('/api/v1/leave-balances');
        $this->actingAs($this->userWithRole(RoleName::HrAdministrator))
            ->putJson('/api/v1/leave-settings', [...$settings, 'year_start_month' => 7])->assertStatus(422);
    }
}
