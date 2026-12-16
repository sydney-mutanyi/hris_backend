<?php

namespace Tests\Feature;

use App\Enums\EmploymentStatus;
use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceReview;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\EmployeeService;
use Database\Seeders\PerformanceScaleSeeder;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Today is 2 March 2026. */
class PerformanceTest extends TestCase
{
    private User $hr;

    private User $headUser;

    private User $bossUser;

    private User $workerUser;

    private Department $department;

    private Employee $head;

    private Employee $boss;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PerformanceScaleSeeder::class);
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator);
        $this->department = Department::factory()->create();
        [$this->headUser, $this->head] = $this->person(RoleName::DepartmentHead);
        $this->department->update(['head_employee_id' => $this->head->id]);
        [$this->bossUser, $this->boss] = $this->person(RoleName::Supervisor);
        [$this->workerUser, $this->worker] = $this->person(RoleName::Employee, ['manager_id' => $this->boss->id]);
    }

    private function person(RoleName $role, array $attributes = []): array
    {
        $user = $this->userWithRole($role);

        return [$user, Employee::factory()->create([
            'user_id' => $user->id, 'department_id' => $this->department->id, ...$attributes,
        ])];
    }

    private function cycle(string $name = 'Annual 2026'): int
    {
        return $this->actingAs($this->hr)->postJson('/api/v1/performance/cycles', [
            'name' => $name, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'due_on' => '2027-01-31',
        ])->assertCreated()->json('data.id');
    }

    private function openCycle(?int $id = null): int
    {
        $id ??= $this->cycle();
        $this->actingAs($this->hr)->postJson("/api/v1/performance/cycles/{$id}/open")->assertOk();

        return $id;
    }

    private function review(?Employee $employee = null): int
    {
        return PerformanceReview::where('employee_id', ($employee ?? $this->worker)->id)->value('id');
    }

    private function url(int $review, string $path = ''): string
    {
        return "/api/v1/performance/reviews/{$review}".($path ? "/{$path}" : '');
    }

    /** @return list<int> objective ids, weighted 60 and 40 */
    private function planned(int $review): array
    {
        return array_column($this->actingAs($this->bossUser)->putJson($this->url($review, 'objectives'), [
            'objectives' => [
                ['kind' => 'objective', 'title' => 'Deliver the portal', 'weight' => 60],
                ['kind' => 'kpi', 'title' => 'Uptime', 'measure' => '99%', 'weight' => 40],
            ],
        ])->assertOk()->json('data.objectives'), 'id');
    }

    private function released(int $review): array
    {
        $ids = $this->planned($review);
        $this->actingAs($this->bossUser)->postJson($this->url($review, 'release'))->assertOk();

        return $ids;
    }

    private function assess(User $user, int $review, string $stage, array $ratings = [], ?string $summary = 'Notes', bool $submit = true)
    {
        $items = [];

        foreach ($ratings as $id => $rating) {
            $items[] = ['id' => $id, 'rating' => $rating, 'comment' => "{$stage} comment"];
        }

        return $this->actingAs($user)->postJson($this->url($review, 'assessment'),
            ['stage' => $stage, 'submit' => $submit, 'summary' => $summary, 'items' => $items]);
    }

    private function stage(int $review): string
    {
        return PerformanceReview::findOrFail($review)->stage->value;
    }

    public function test_opening_a_cycle_starts_a_review_for_current_employees_and_tells_them(): void
    {
        $leaver = Employee::factory()->create(['department_id' => $this->department->id, 'employment_status' => 'resigned']);
        Notification::fake();
        $cycle = $this->cycle();
        $this->assertSame(0, PerformanceReview::count());

        $this->openCycle($cycle);

        $this->assertSame(3, PerformanceReview::count());
        $this->assertDatabaseMissing('performance_reviews', ['employee_id' => $leaver->id]);
        Notification::assertSentTo($this->workerUser, AppNotification::class,
            fn (AppNotification $n) => $n->title === 'Performance review started');
        Notification::assertSentTo($this->bossUser, AppNotification::class,
            fn (AppNotification $n) => $n->title === 'Objectives to set');
        $this->actingAs($this->hr)->postJson("/api/v1/performance/cycles/{$cycle}/open")->assertStatus(422);
    }

    public function test_a_review_travels_every_stage_and_the_result_is_weighted(): void
    {
        $this->openCycle();
        $review = $this->review();
        [$a, $b] = $this->released($review);

        $this->assess($this->workerUser, $review, 'self', [$a => 5, $b => 5])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 4, $b => 3])->assertOk();
        $this->assertSame('head', $this->stage($review));
        $this->assess($this->headUser, $review, 'head', summary: 'Agreed')->assertOk();
        $this->assess($this->hr, $review, 'hr', summary: 'Final')->assertOk()
            ->assertJsonPath('data.stage', 'completed')
            ->assertJsonPath('data.final_score', 3.6)
            ->assertJsonPath('data.final_rating', 'Exceeds expectations');

        $this->actingAs($this->workerUser)->getJson($this->url($review))->assertOk()
            ->assertJsonPath('data.supervisor.score', 3.6)
            ->assertJsonPath('data.head.summary', 'Agreed')
            ->assertJsonPath('data.objectives.0.supervisor_rating', 4)
            ->assertJsonPath('data.history', null);
        $this->assertDatabaseHas('audit_logs', ['action' => 'performance.finalised']);
    }

    public function test_the_employee_sees_ratings_only_after_hr_finalises(): void
    {
        $this->openCycle();
        $review = $this->review();
        [$a, $b] = $this->released($review);
        $this->assess($this->workerUser, $review, 'self', [$a => 4, $b => 4])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 2, $b => 2])->assertOk();
        $this->assess($this->headUser, $review, 'head', summary: 'Private for now')->assertOk();

        $seen = $this->actingAs($this->workerUser)->getJson($this->url($review))->assertOk()
            ->assertJsonPath('data.self.score', 4)
            ->assertJsonPath('data.supervisor', null)
            ->assertJsonPath('data.head', null)
            ->assertJsonPath('data.hr', null)
            ->assertJsonPath('data.history', null)
            ->assertJsonPath('data.final_score', null);
        $this->assertArrayNotHasKey('supervisor_rating', $seen->json('data.objectives.0'));
        $this->assertStringNotContainsString('Private for now', $seen->getContent());
    }

    public function test_objectives_can_be_edited_and_removed_before_release(): void
    {
        $this->openCycle();
        $review = $this->review();
        [$a] = $this->planned($review);

        $this->actingAs($this->bossUser)->putJson($this->url($review, 'objectives'), [
            'objectives' => [['id' => $a, 'kind' => 'objective', 'title' => 'Deliver the portal on time', 'weight' => 100]],
        ])->assertOk()->assertJsonCount(1, 'data.objectives')->assertJsonPath('data.objectives.0.id', $a);
        $this->putJson($this->url($review, 'objectives'), [
            'objectives' => [['id' => 999999, 'kind' => 'kpi', 'title' => 'Not mine', 'weight' => 100]],
        ])->assertStatus(422);
    }

    public function test_unsent_drafts_stay_with_their_writer(): void
    {
        $this->openCycle();
        $review = $this->review();
        [$a, $b] = $this->released($review);
        $this->assess($this->workerUser, $review, 'self', [$a => 3], 'My draft', submit: false)->assertOk();

        $this->actingAs($this->bossUser)->getJson($this->url($review))->assertOk()->assertJsonPath('data.self', null);

        $this->assess($this->workerUser, $review, 'self', [$a => 3, $b => 3])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 1], 'Boss draft', submit: false)->assertOk();

        $this->actingAs($this->headUser)->getJson($this->url($review))->assertOk()->assertJsonPath('data.supervisor', null);
    }

    public function test_weights_must_total_one_hundred_and_every_objective_must_be_rated(): void
    {
        $this->openCycle();
        $review = $this->review();
        $this->actingAs($this->bossUser)->putJson($this->url($review, 'objectives'), [
            'objectives' => [['kind' => 'objective', 'title' => 'Half', 'weight' => 50]],
        ])->assertOk();
        $this->postJson($this->url($review, 'release'))->assertStatus(422)->assertJsonValidationErrors('objectives');

        [$a, $b] = $this->released($review);
        $this->assess($this->workerUser, $review, 'self', [$a => 3])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assess($this->workerUser, $review, 'self', [$a => 9, $b => 3])->assertStatus(422);
        $this->assertSame('self', $this->stage($review));
    }

    public function test_only_the_right_person_acts_at_each_stage(): void
    {
        $this->openCycle();
        $review = $this->review();

        // The employee neither sets nor releases their own objectives.
        $this->actingAs($this->workerUser)->putJson($this->url($review, 'objectives'), ['objectives' => []])->assertForbidden();
        [$a, $b] = $this->released($review);

        $this->assess($this->bossUser, $review, 'self', [$a => 3, $b => 3])->assertForbidden();
        $this->assess($this->hr, $review, 'self', [$a => 3, $b => 3])->assertForbidden();
        $this->assess($this->workerUser, $review, 'self', [$a => 3, $b => 3])->assertOk();

        $this->assess($this->workerUser, $review, 'supervisor', [$a => 5, $b => 5])->assertForbidden();
        // A form from an earlier stage is refused.
        $this->assess($this->bossUser, $review, 'head')->assertStatus(422);
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 3, $b => 3])->assertOk();
        // The supervisor does not also check their own assessment.
        $this->assess($this->bossUser, $review, 'head')->assertForbidden();
    }

    public function test_nobody_outside_the_reporting_line_can_find_a_review(): void
    {
        $this->openCycle();
        $review = $this->review();
        $elsewhere = Department::factory()->create();
        [$stranger] = $this->person(RoleName::Supervisor, ['department_id' => $elsewhere->id]);
        [$colleague] = $this->person(RoleName::Employee);

        $this->actingAs($stranger)->getJson($this->url($review))->assertNotFound();
        $this->actingAs($colleague)->getJson($this->url($review))->assertNotFound();
        $this->getJson('/api/v1/performance/reviews')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->superAdmin())->getJson($this->url($review))->assertNotFound();
        $this->actingAs($this->headUser)->getJson($this->url($review))->assertOk();
    }

    public function test_hr_cannot_finalise_or_see_ahead_on_their_own_review(): void
    {
        $record = Employee::factory()->create([
            'user_id' => $this->hr->id, 'department_id' => $this->department->id, 'manager_id' => $this->boss->id,
        ]);
        $this->openCycle();
        $review = $this->review($record);
        [$a, $b] = $this->released($review);
        $this->assess($this->hr, $review, 'self', [$a => 5, $b => 5])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 2, $b => 2])->assertOk();
        $this->assess($this->headUser, $review, 'head')->assertOk();

        $this->actingAs($this->hr)->getJson($this->url($review))->assertOk()
            ->assertJsonPath('data.supervisor', null)->assertJsonPath('data.abilities.assess', null)
            ->assertJsonPath('data.abilities.cancel', false);
        $this->assess($this->hr, $review, 'hr')->assertForbidden();
    }

    public function test_a_review_can_be_sent_back_with_a_reason(): void
    {
        $this->openCycle();
        $review = $this->review();
        [$a, $b] = $this->released($review);
        $this->assess($this->workerUser, $review, 'self', [$a => 3, $b => 3])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 3, $b => 3])->assertOk();

        $this->actingAs($this->headUser)->postJson($this->url($review, 'return'))->assertStatus(422);
        $this->postJson($this->url($review, 'return'), ['reason' => 'Explain the rating'])->assertOk()
            ->assertJsonPath('data.stage', 'supervisor');
        $this->assertNull(PerformanceReview::find($review)->supervisor_score);
        $this->actingAs($this->bossUser)->getJson($this->url($review))
            ->assertJsonPath('data.return_reason', 'Explain the rating')
            ->assertJsonPath('data.objectives.0.supervisor_rating', 3);
        $this->actingAs($this->workerUser)->getJson($this->url($review))->assertJsonPath('data.return_reason', null);
    }

    public function test_without_a_separate_head_the_review_goes_straight_to_hr(): void
    {
        $this->department->update(['head_employee_id' => $this->boss->id]);
        $this->openCycle();
        $review = $this->review();
        [$a, $b] = $this->released($review);
        $this->assess($this->workerUser, $review, 'self', [$a => 3, $b => 3])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 3, $b => 3])->assertOk();

        $this->assertSame('hr', $this->stage($review));
        $this->actingAs($this->hr)->postJson($this->url($review, 'return'), ['reason' => 'Check'])->assertOk()
            ->assertJsonPath('data.stage', 'supervisor');
    }

    public function test_a_missing_self_assessment_can_be_skipped_by_the_supervisor_only(): void
    {
        $this->openCycle();
        $review = $this->review();
        $this->released($review);

        $this->actingAs($this->workerUser)->postJson($this->url($review, 'skip-self'), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->bossUser)->postJson($this->url($review, 'skip-self'), ['reason' => 'On long leave'])
            ->assertOk()->assertJsonPath('data.stage', 'supervisor');
    }

    public function test_the_action_list_holds_only_what_waits_for_that_person(): void
    {
        $this->openCycle();
        $ids = fn (User $u) => $this->actingAs($u)->getJson('/api/v1/performance/reviews?view=action')
            ->assertOk()->json('data.*.id');

        $this->assertContains($this->review(), $ids($this->bossUser));
        $this->assertNotContains($this->review(), $ids($this->headUser));
        $this->assertSame([], $ids($this->workerUser));
        $this->released($this->review());
        $this->assertSame([$this->review()], $ids($this->workerUser));
    }

    public function test_changing_the_scale_leaves_open_cycles_alone(): void
    {
        $this->openCycle();
        $this->actingAs($this->headUser)->putJson('/api/v1/performance/scale', ['levels' => []])->assertForbidden();
        $this->actingAs($this->hr)->putJson('/api/v1/performance/scale', [
            'levels' => [['label' => 'Not met'], ['label' => 'Met'], ['label' => 'Exceeded']],
        ])->assertOk()->assertJsonPath('data.2.value', 3);

        $this->getJson($this->url($this->review()))->assertJsonCount(5, 'data.scale');
        $next = $this->openCycle($this->cycle('Mid year 2026'));
        $this->getJson("/api/v1/performance/cycles/{$next}")->assertJsonCount(3, 'data.scale');
    }

    public function test_heads_set_targets_for_their_own_department_and_objectives_may_support_them(): void
    {
        $cycle = $this->cycle();
        $other = Department::factory()->create();
        $body = ['department_id' => $this->department->id, 'title' => 'Digitise records'];

        $this->actingAs($this->workerUser)->postJson("/api/v1/performance/cycles/{$cycle}/targets", $body)->assertForbidden();
        $this->actingAs($this->headUser)->postJson("/api/v1/performance/cycles/{$cycle}/targets",
            [...$body, 'department_id' => $other->id])->assertForbidden();
        $target = $this->postJson("/api/v1/performance/cycles/{$cycle}/targets", $body)->assertCreated()->json('data.id');
        $this->actingAs($this->workerUser)->getJson('/api/v1/performance/targets')->assertJsonCount(0, 'data');

        $this->openCycle($cycle);
        $this->actingAs($this->workerUser)->getJson('/api/v1/performance/targets')->assertJsonPath('data.0.id', $target);
        $this->actingAs($this->bossUser)->putJson($this->url($this->review(), 'objectives'), [
            'objectives' => [['kind' => 'objective', 'title' => 'Scan files', 'weight' => 100, 'performance_target_id' => $target]],
        ])->assertOk()->assertJsonPath('data.objectives.0.target', 'Digitise records');
    }

    public function test_closing_with_unfinished_reviews_must_be_confirmed(): void
    {
        $cycle = $this->openCycle();

        $this->actingAs($this->hr)->postJson("/api/v1/performance/cycles/{$cycle}/close")->assertStatus(422)
            ->assertJsonValidationErrors('cancel_unfinished');
        $this->postJson("/api/v1/performance/cycles/{$cycle}/close", ['cancel_unfinished' => true])->assertOk()
            ->assertJsonPath('data.status', 'closed');
        $this->assertSame('cancelled', $this->stage($this->review()));
        $this->deleteJson("/api/v1/performance/cycles/{$cycle}")->assertStatus(422);
    }

    public function test_leaving_employment_cancels_the_open_review(): void
    {
        $this->openCycle();
        $this->actingAs($this->hr);
        app(EmployeeService::class)->changeStatus($this->hr, $this->worker, EmploymentStatus::Resigned,
            '2026-03-02', 'Left', false);

        $this->assertSame('cancelled', $this->stage($this->review()));
    }

    public function test_dashboard_and_report_follow_the_same_visibility(): void
    {
        $this->openCycle();
        $review = $this->review();
        [$a, $b] = $this->released($review);

        $this->actingAs($this->workerUser)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.personal.reviews.0.stage', 'self')
            ->assertJsonPath('data.personal.reviews_waiting', 1);
        $this->actingAs($this->hr)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.organisation.performance.reviews', 3)
            ->assertJsonPath('data.organisation.performance.completed', 0);

        $this->assess($this->workerUser, $review, 'self', [$a => 4, $b => 4])->assertOk();
        $this->assess($this->bossUser, $review, 'supervisor', [$a => 2, $b => 2])->assertOk();

        $this->actingAs($this->headUser)->getJson('/api/v1/dashboard')
            ->assertJsonPath('data.team.performance.awaiting_me', 2);
        $rows = collect($this->getJson('/api/v1/reports/performance')->assertOk()->json('data'));
        $mine = $rows->firstWhere('number', $this->worker->employee_number);
        $this->assertEquals(2, $mine['supervisor_score']);
        $own = $rows->firstWhere('number', $this->head->employee_number);
        $this->assertNull($own['supervisor_score']);
        $this->actingAs($this->workerUser)->getJson('/api/v1/reports/performance')->assertForbidden();
    }
}
