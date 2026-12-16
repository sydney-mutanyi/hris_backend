<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Notifications\LeaveNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;

class LeaveWorkflowTest extends LeaveTestCase
{
    public function test_the_full_workflow_from_application_to_approval(): void
    {
        $this->policy();

        $id = $this->apply('2026-03-09', '2026-03-13')->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.days', 5)
            ->assertJsonPath('data.waiting_for', [$this->bossUser->name])
            ->json('data.id');

        $this->assertEquals(5, $this->balance()->pending);
        $this->assertSame(1, $this->bossUser->notifications()->count());
        $this->actingAs($this->bossUser)->getJson('/api/v1/leaves?view=approvals')->assertJsonPath('meta.total', 1);
        $this->actingAs($this->hrUser)->getJson('/api/v1/leaves?view=approvals')->assertJsonPath('meta.total', 0);

        // HR cannot jump ahead of the supervisor without override.
        $this->act($this->hrUser, $id, 'approve')->assertForbidden();

        $this->act($this->bossUser, $id, 'approve', ['comment' => 'Fine'])->assertOk()
            ->assertJsonPath('data.status', 'under_review');
        $this->assertEquals(0, $this->balance()->used);
        $this->assertSame(1, $this->hrUser->notifications()->count());
        $this->act($this->bossUser, $id, 'approve')->assertForbidden();

        $this->act($this->hrUser, $id, 'approve')->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approvals.0.decided_by', $this->bossUser->name)
            ->assertJsonPath('data.approvals.0.acted_as', 'assigned')
            ->assertJsonPath('data.approvals.1.decision', 'approved');

        $balance = $this->balance();
        $this->assertEquals([5, 0, 15], [$balance->used, $balance->pending, $balance->available()]);
        $this->assertLedgerMatches();

        $this->assertEqualsCanonicalizing(
            ['submitted', 'approved'],
            $this->workerUser->notifications()->get()->pluck('data.event')->all(),
        );
        $this->assertDatabaseMissing('notification_deliveries', ['status' => 'queued']);
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $this->workerUser->id, 'status' => 'sent']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.approved', 'user_id' => $this->hrUser->id]);
    }

    public function test_rejection_needs_a_comment_and_releases_the_days(): void
    {
        $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-10')->json('data.id');

        $this->act($this->bossUser, $id, 'reject')->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->act($this->bossUser, $id, 'reject', ['comment' => 'Busy week'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.approvals.1.decision', 'skipped');

        $this->assertEquals(20, $this->balance()->available());
        $this->act($this->hrUser, $id, 'approve')->assertStatus(422);
        $this->assertLedgerMatches();
    }

    public function test_cancelling_releases_or_restores_days_according_to_timing(): void
    {
        $this->policy(steps: ['supervisor']);
        $pending = $this->apply('2026-03-09', '2026-03-10')->json('data.id');
        $approved = $this->apply('2026-04-06', '2026-04-08')->json('data.id');
        $this->act($this->bossUser, $approved, 'approve')->assertOk();

        $this->act($this->workerUser, $pending, 'cancel', ['reason' => 'Plans changed'])->assertOk();
        $this->act($this->workerUser, $approved, 'cancel', ['reason' => 'Plans changed'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals(20, $this->balance()->available());

        $started = $this->apply('2026-03-16', '2026-03-18')->json('data.id');
        $this->act($this->bossUser, $started, 'approve')->assertOk();
        $this->travelTo('2026-03-17 09:00:00');

        $this->act($this->workerUser, $started, 'cancel', ['reason' => 'x'])->assertStatus(422);
        $this->act($this->bossUser, $started, 'cancel', ['reason' => 'x'])->assertStatus(422);
        $this->act($this->userWithRole(RoleName::HrAdministrator), $started, 'cancel', ['reason' => 'Recalled'])->assertOk();
        $this->assertEquals(20, $this->balance()->available());
        $this->assertLedgerMatches();
    }

    public function test_nobody_decides_their_own_leave(): void
    {
        $this->policy(steps: ['hr']);
        $hrAdmin = $this->userWithRole(RoleName::HrAdministrator);
        Employee::factory()->create(['user_id' => $hrAdmin->id, 'joined_on' => '2024-01-01']);

        $id = $this->apply('2026-03-09', '2026-03-09', as: $hrAdmin)->assertCreated()->json('data.id');

        $this->act($hrAdmin, $id, 'approve')->assertForbidden();
        $this->act($this->hrUser, $id, 'approve')->assertOk();
    }

    public function test_the_head_substitutes_for_an_absent_or_missing_supervisor(): void
    {
        $this->policy(steps: ['supervisor']);
        $id = $this->apply('2026-03-23', '2026-03-24')->json('data.id');

        // Present supervisor: the head is not yet entitled to decide.
        $this->act($this->headUser, $id, 'approve')->assertForbidden();

        $away = $this->apply('2026-03-02', '2026-03-06', as: $this->bossUser)->json('data.id');
        $this->act($this->headUser, $away, 'approve')->assertOk();

        $this->act($this->headUser, $id, 'approve')->assertOk()->assertJsonPath('data.approvals.0.acted_as', 'substitute');

        // No manager at all.
        $this->worker->update(['manager_id' => null]);
        $this->apply('2026-04-06', '2026-04-06')->assertJsonPath('data.waiting_for', [$this->headUser->name]);
    }

    public function test_a_manager_without_the_permission_is_passed_over(): void
    {
        $this->policy(steps: ['supervisor']);
        $this->bossUser->syncRoles(['Employee']);

        $id = $this->apply('2026-03-09', '2026-03-09')
            ->assertJsonPath('data.waiting_for', [$this->headUser->name])->json('data.id');
        $this->act($this->bossUser, $id, 'approve')->assertNotFound();
    }

    public function test_hr_acts_when_nobody_else_can_and_an_override_is_recorded(): void
    {
        $this->policy(steps: ['department_head']);
        $id = $this->apply('2026-03-09', '2026-03-09', as: $this->headUser)
            ->assertCreated()->assertJsonPath('data.waiting_for', [$this->hrUser->name])->json('data.id');
        $this->act($this->hrUser, $id, 'approve')->assertOk()->assertJsonPath('data.approvals.0.acted_as', 'substitute');

        $other = $this->apply('2026-03-10', '2026-03-10')->json('data.id');
        $this->act($this->userWithRole(RoleName::HrAdministrator), $other, 'approve')
            ->assertOk()->assertJsonPath('data.approvals.0.acted_as', 'override');
    }

    public function test_applications_are_invisible_outside_their_audience(): void
    {
        $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-09')->json('data.id');
        [$stranger] = $this->staff(RoleName::Employee);
        $url = "/api/v1/leaves/{$id}";

        $this->actingAs($stranger)->getJson($url)->assertNotFound();
        $this->act($stranger, $id, 'approve')->assertNotFound();
        $this->act($stranger, $id, 'cancel', ['reason' => 'x'])->assertNotFound();
        $this->getJson("/api/v1/leave-balances?employee_id={$this->worker->id}")->assertNotFound();
        $this->getJson("/api/v1/leave-balances/{$this->balance()->id}/transactions")->assertNotFound();
        $this->getJson('/api/v1/leave-reports/balances')->assertForbidden();
        $this->getJson('/api/v1/leaves?view=all')->assertJsonPath('meta.total', 0);

        foreach ([$this->bossUser, $this->headUser, $this->hrUser] as $user) {
            $this->actingAs($user)->getJson($url)->assertOk();
        }
    }

    public function test_drafts_are_private_editable_and_hold_no_days(): void
    {
        $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-09', ['submit' => '0'])->assertCreated()
            ->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->actingAs($this->bossUser)->getJson("/api/v1/leaves/{$id}")->assertNotFound();
        $this->actingAs($this->hrUser)->getJson("/api/v1/leaves/{$id}")->assertNotFound();
        $this->actingAs($this->workerUser)->post("/api/v1/leaves/{$id}", [
            'leave_type_id' => $this->annual->id, 'start_date' => '2026-03-10', 'end_date' => '2026-03-11',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.start_date', '2026-03-10');
        $this->assertDatabaseCount('leave_transactions', 0);

        $this->act($this->workerUser, $id, 'submit')->assertOk()->assertJsonPath('data.days', 2);
        $this->act($this->workerUser, $id, 'submit')->assertStatus(422);
        $this->actingAs($this->workerUser)->deleteJson("/api/v1/leaves/{$id}")->assertStatus(422);
    }

    public function test_required_attachments_are_private(): void
    {
        $this->policy();
        $this->annual->update(['requires_attachment' => true]);

        $this->apply('2026-03-09', '2026-03-09')->assertStatus(422)->assertJsonValidationErrors('attachment');
        $this->assertSame(0, LeaveApplication::count());

        $id = $this->apply('2026-03-09', '2026-03-09', [
            'attachment' => UploadedFile::fake()->createWithContent('note.pdf', '%PDF-1.4'),
        ])->assertCreated()->assertJsonPath('data.attachment_name', 'note.pdf')->json('data.id');
        $url = "/api/v1/leaves/{$id}/attachment";

        $this->actingAs($this->workerUser)->get($url)->assertOk()->assertDownload('note.pdf');
        $this->actingAs($this->hrUser)->get($url)->assertOk();
        $this->actingAs($this->bossUser)->getJson($url)->assertForbidden();
        $this->actingAs($this->superAdmin())->getJson($url)->assertForbidden();
    }

    public function test_leaving_the_organisation_withdraws_waiting_applications(): void
    {
        $this->policy();
        $id = $this->apply('2026-03-09', '2026-03-10')->json('data.id');

        $this->actingAs($this->userWithRole(RoleName::HrAdministrator))
            ->patchJson("/api/v1/employees/{$this->worker->id}/status", [
                'employment_status' => 'resigned', 'effective_on' => '2026-03-02', 'reason' => 'Left',
            ])->assertOk();

        $this->assertSame('cancelled', $this->application($id)->status->value);
        $this->assertEquals(0, $this->balance()->pending);
        $this->assertLedgerMatches();
    }

    public function test_messages_are_private_to_their_recipient_and_can_be_marked_read(): void
    {
        $this->policy();
        $this->apply('2026-03-09', '2026-03-09', ['reason' => 'Confidential matter']);
        $message = $this->bossUser->notifications()->firstOrFail();

        $this->actingAs($this->bossUser)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 1);
        $this->assertStringNotContainsString('Confidential', $this->getJson('/api/v1/notifications')->getContent());
        $this->actingAs($this->workerUser)->postJson("/api/v1/notifications/{$message->id}/read")->assertNotFound();
        $this->actingAs($this->bossUser)->postJson("/api/v1/notifications/{$message->id}/read")->assertOk();
        $this->getJson('/api/v1/notifications?unread=1')->assertJsonPath('meta.total', 0);
    }

    public function test_email_stays_queued_until_sent_and_failures_are_recorded(): void
    {
        $this->policy();
        Notification::fake();
        $this->apply('2026-03-09', '2026-03-09')->assertCreated();

        // Nothing has left yet, so nothing claims to have.
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $this->bossUser->id, 'status' => 'queued']);

        $sent = Notification::sent($this->bossUser, LeaveNotification::class)->first();
        $sent->failed(new \RuntimeException('Mail server refused'));

        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => $sent->id, 'status' => 'failed', 'error' => 'Mail server refused',
        ]);
    }
}
