<?php

namespace Tests\Feature;


class LeaveHalfDayAndRecallTest extends LeaveTestCase
{
    private function half(bool $startsMidday, bool $endsMidday): array
    {
        return ['starts_midday' => $startsMidday ? '1' : '0', 'ends_midday' => $endsMidday ? '1' : '0'];
    }

    /** Approved leave from Monday 9 to Friday 13 March, viewed on Wednesday 11. */
    private function leaveUnderWay(array $extra = []): int
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-09', '2026-03-13', $extra)->assertCreated()->json('data.id');
        $this->act($this->bossUser, $id, 'approve')->assertOk();
        $this->travelTo('2026-03-11 09:00:00');

        return $id;
    }

    private function recall(int $id, string $date, bool $midday = false, $as = null)
    {
        return $this->act($as ?? $this->hrUser, $id, 'recall',
            ['return_date' => $date, 'returns_midday' => $midday, 'reason' => 'Urgent audit']);
    }

    public function test_half_days_are_counted_reserved_and_deducted(): void
    {
        $this->policy(steps: ['supervisor']);

        $id = $this->apply('2026-03-09', '2026-03-09', $this->half(false, true))->assertCreated()
            ->assertJsonPath('data.days', 0.5)
            ->assertJsonPath('data.ends_midday', true)
            ->json('data.id');
        $this->assertEquals(0.5, $this->balance()->pending);

        $this->act($this->bossUser, $id, 'approve')->assertOk();
        $this->assertEquals(19.5, $this->balance()->available());

        $this->apply('2026-03-16', '2026-03-18', $this->half(true, true))->assertCreated()->assertJsonPath('data.days', 2);
        $this->assertLedgerMatches();
    }

    public function test_the_two_halves_of_a_day_do_not_overlap_but_the_same_half_does(): void
    {
        $this->policy();
        $this->apply('2026-03-09', '2026-03-09', $this->half(false, true))->assertCreated();

        $this->apply('2026-03-09', '2026-03-09', $this->half(false, true))->assertStatus(422);
        $this->apply('2026-03-09', '2026-03-09')->assertStatus(422);
        $this->apply('2026-03-09', '2026-03-10', $this->half(true, false))->assertCreated()->assertJsonPath('data.days', 1.5);
    }

    public function test_half_days_are_refused_when_meaningless_or_not_allowed(): void
    {
        $policy = $this->policy();

        $this->apply('2026-03-09', '2026-03-09', $this->half(true, true))->assertStatus(422);
        // Saturday is not a working day.
        $this->apply('2026-03-07', '2026-03-10', $this->half(true, false))->assertStatus(422);

        $policy->update(['allows_half_days' => false]);
        $this->apply('2026-03-09', '2026-03-09', $this->half(false, true))->assertStatus(422);
        $this->apply('2026-03-09', '2026-03-09')->assertCreated();
    }

    public function test_recall_shortens_the_leave_and_restores_unused_days(): void
    {
        $id = $this->leaveUnderWay();

        $this->recall($id, '2026-03-12')->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.end_date', '2026-03-11')
            ->assertJsonPath('data.days', 3)
            ->assertJsonPath('data.recall.original_end_date', '2026-03-13')
            ->assertJsonPath('data.recall.original_days', 5)
            ->assertJsonPath('data.recall.by', $this->hrUser->name);

        $this->assertEquals([3, 17], [$this->balance()->used, $this->balance()->available()]);
        $this->assertContains('recalled', $this->workerUser->notifications()->get()->pluck('data.event')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.recalled', 'user_id' => $this->hrUser->id]);
        $this->assertLedgerMatches();
    }

    public function test_a_return_at_midday_and_a_second_recall_keep_the_original(): void
    {
        $id = $this->leaveUnderWay();

        $this->recall($id, '2026-03-13', true)->assertOk()->assertJsonPath('data.days', 4.5);
        $this->recall($id, '2026-03-12')->assertOk()
            ->assertJsonPath('data.days', 3)
            ->assertJsonPath('data.ends_midday', false)
            ->assertJsonPath('data.recall.original_days', 5);

        $this->assertEquals(3, $this->balance()->used);
        $this->assertLedgerMatches();
    }

    public function test_recall_is_limited_to_hr_and_to_valid_dates(): void
    {
        $id = $this->leaveUnderWay();

        $this->recall($id, '2026-03-12', as: $this->workerUser)->assertForbidden();
        $this->recall($id, '2026-03-12', as: $this->bossUser)->assertForbidden();
        $this->recall($id, '2026-03-10')->assertStatus(422)->assertJsonValidationErrors('return_date');
        $this->recall($id, '2026-03-16')->assertStatus(422)->assertJsonValidationErrors('return_date');
        $this->act($this->hrUser, $id, 'recall', ['return_date' => '2026-03-12'])->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->assertEquals(5, $this->balance()->used);
    }

    public function test_leave_not_under_way_cannot_be_recalled(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-09', '2026-03-13')->json('data.id');
        $this->recall($id, '2026-03-12')->assertStatus(422);

        $this->act($this->bossUser, $id, 'approve')->assertOk();
        // Not yet started: this is a cancellation.
        $this->recall($id, '2026-03-12')->assertStatus(422);
    }

    public function test_leave_cannot_be_recalled_away_entirely(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-02', '2026-03-04')->json('data.id');
        $this->act($this->bossUser, $id, 'approve')->assertOk();

        $this->recall($id, '2026-03-02')->assertStatus(422)->assertJsonValidationErrors('return_date');
    }
}
