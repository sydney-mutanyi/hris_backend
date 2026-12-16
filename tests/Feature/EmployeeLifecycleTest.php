<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmployeeLifecycleTest extends TestCase
{
    private User $hr;

    private Employee $joiner;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2026-03-02 09:00:00');
        $this->hr = $this->userWithRole(RoleName::HrAdministrator, ['name' => 'Hera']);
        $this->joiner = Employee::factory()->create();
        $this->actingAs($this->hr);
    }

    private function url(string $path = 'lifecycle'): string
    {
        return "/api/v1/employees/{$this->joiner->id}/{$path}";
    }

    private function invite(): User
    {
        $this->postJson($this->url('account'), ['account_email' => 'new@example.com'])->assertOk()
            ->assertJsonPath('data.account.state', 'invited');

        return $this->joiner->refresh()->user;
    }

    public function test_a_new_record_has_no_account_and_nothing_done(): void
    {
        $response = $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.account.state', 'none')
            ->assertJsonPath('data.onboarding_id', null)
            ->assertJsonPath('data.abilities.start', true);

        $this->assertSame([false, false, false, false, false, false], array_column($response->json('data.steps'), 'done'));
    }

    public function test_invitations_are_listed_with_their_standing(): void
    {
        $this->invite();
        $this->postJson($this->url('invitation'))->assertOk();
        Notification::assertSentTimes(InvitationNotification::class, 2);

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.account.state', 'invited')
            ->assertJsonPath('data.account.invitations.0.status', 'pending')
            ->assertJsonPath('data.account.invitations.0.sent_by', 'Hera')
            ->assertJsonPath('data.account.invitations.1.status', 'replaced')
            ->assertJsonPath('data.steps.0.done', true)
            ->assertJsonPath('data.steps.1.done', false);

        $this->travel(4)->days();

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.account.state', 'expired')
            ->assertJsonPath('data.account.invitations.0.status', 'expired')
            ->assertJsonPath('data.account.abilities.invite', true);
    }

    public function test_an_accepted_invitation_cannot_be_sent_again(): void
    {
        $this->invite()->forceFill(['password_set_at' => now()])->save();

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.account.state', 'active')
            ->assertJsonPath('data.account.invitations.0.status', 'accepted')
            ->assertJsonPath('data.account.abilities.invite', false);
        $this->postJson($this->url('invitation'))->assertJsonValidationErrors('user');
    }

    public function test_a_person_sees_their_own_progress_but_cannot_invite_themselves(): void
    {
        $user = $this->userWithRole();
        $this->joiner->forceFill(['user_id' => $user->id])->save();
        $this->actingAs($user);

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.account.email', $user->email)
            ->assertJsonPath('data.account.abilities.manage', false)
            ->assertJsonPath('data.abilities.start', false);
        $this->postJson($this->url('invitation'))->assertForbidden();
    }

    public function test_a_supervisor_may_not_read_another_persons_progress(): void
    {
        $boss = $this->userWithRole(RoleName::Supervisor);
        $own = Employee::factory()->create(['user_id' => $boss->id]);
        $this->joiner->update(['manager_id' => $own->id]);
        $this->actingAs($boss);

        $this->getJson($this->url())->assertForbidden();
        $this->postJson($this->url('invitation'))->assertForbidden();
    }

    public function test_narrowing_leave_to_one_person_never_widens_access(): void
    {
        $this->actingAs($this->userWithRole())
            ->getJson("/api/v1/leaves?view=all&employee_id={$this->joiner->id}")
            ->assertOk()->assertJsonPath('meta.total', 0);
    }
}
