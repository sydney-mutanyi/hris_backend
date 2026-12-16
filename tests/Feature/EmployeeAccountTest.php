<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\PasswordReplacedNotification;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmployeeAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function payload(array $extra = []): array
    {
        return [
            'first_name' => 'Amina',
            'last_name' => 'Otieno',
            'employment_type' => 'permanent',
            'probation_status' => 'on_probation',
            'department_id' => Department::factory()->create()->id,
            'designation_id' => Designation::factory()->create()->id,
            'joined_on' => '2026-01-05',
            ...$extra,
        ];
    }

    private function hr(): User
    {
        return $this->userWithRole(RoleName::HrAdministrator);
    }

    private function staff(array $attributes = []): array
    {
        $user = $this->userWithRole(RoleName::Employee, $attributes);

        return [$user, Employee::factory()->create(['user_id' => $user->id])];
    }

    private function signIn(string $name, string $password)
    {
        Auth::forgetGuards();
        $this->app['cache']->flush();

        return $this->postJson('/api/v1/auth/login', ['email' => $name, 'password' => $password]);
    }

    public function test_every_new_employee_gets_an_account_even_without_email(): void
    {
        $response = $this->actingAs($this->hr())->postJson('/api/v1/employees', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.account.email', null)
            ->assertJsonPath('data.account.state', 'temporary')
            ->assertJsonPath('data.credentials.sign_in', 'EMP-0001');

        $employee = Employee::with('user')->firstOrFail();
        $this->assertSame(['Employee'], $employee->user->roles->pluck('name')->all());
        $this->assertTrue(Hash::check($response->json('data.credentials.temporary_password'), $employee->user->password));

        // Shown once only.
        $this->getJson("/api/v1/employees/{$employee->id}")->assertOk()->assertJsonMissingPath('data.credentials');
        Notification::assertNothingSent();
    }

    public function test_an_email_gets_an_invitation_unless_a_temporary_password_is_asked_for(): void
    {
        $this->actingAs($this->hr());

        $this->postJson('/api/v1/employees', $this->payload(['account_email' => 'a@example.com']))
            ->assertCreated()->assertJsonMissingPath('data.credentials');
        Notification::assertSentTo(User::where('email', 'a@example.com')->first(), InvitationNotification::class);

        $this->postJson('/api/v1/employees', $this->payload(['account_email' => 'b@example.com', 'account_access' => 'temporary']))
            ->assertCreated()->assertJsonPath('data.credentials.sign_in', 'b@example.com');
        Notification::assertNotSentTo(User::where('email', 'b@example.com')->first(), InvitationNotification::class);
    }

    public function test_a_temporary_password_signs_in_by_employee_number_and_must_be_replaced(): void
    {
        $credentials = $this->actingAs($this->hr())->postJson('/api/v1/employees', $this->payload())
            ->json('data.credentials');

        $this->signIn('EMP-0001', 'wrong')->assertStatus(422);
        $this->signIn('EMP-0001', $credentials['temporary_password'])->assertOk()
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.sign_in', 'EMP-0001');

        $this->getJson('/api/v1/dashboard')->assertForbidden();
        $this->getJson('/api/v1/auth/me')->assertOk();
        $this->putJson('/api/v1/auth/password', [
            'current_password' => $credentials['temporary_password'],
            'password' => 'Chosen-Passw0rd', 'password_confirmation' => 'Chosen-Passw0rd',
        ])->assertOk();
        $this->getJson('/api/v1/dashboard')->assertOk();

        $this->signIn('EMP-0001', 'Chosen-Passw0rd')->assertOk()->assertJsonPath('data.must_change_password', false);
    }

    public function test_an_expired_temporary_password_does_not_sign_in(): void
    {
        $credentials = $this->actingAs($this->hr())->postJson('/api/v1/employees', $this->payload())
            ->json('data.credentials');

        $this->travel(73)->hours();
        $this->signIn('EMP-0001', $credentials['temporary_password'])->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This temporary password has expired. Ask HR or an administrator for a new one.');
        $this->assertGuest('web');
    }

    public function test_hr_resets_passwords_by_link_or_temporary_password(): void
    {
        [$user, $employee] = $this->staff(['password_set_at' => now()]);
        $url = "/api/v1/employees/{$employee->id}/account/password";
        $this->actingAs($this->hr());

        // Asking twice is not silently throttled.
        $this->postJson($url, ['method' => 'link'])->assertOk();
        $this->postJson($url, ['method' => 'link'])->assertOk();
        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 2);

        $password = $this->postJson($url, ['method' => 'temporary'])->assertOk()
            ->assertJsonPath('data.account.state', 'temporary')
            ->json('data.credentials.temporary_password');
        Notification::assertSentTo($user, PasswordReplacedNotification::class);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertStringNotContainsString($password, AuditLog::all()->toJson());

        $this->signIn($user->email, 'password')->assertStatus(422);
        $this->signIn($user->email, $password)->assertOk();
    }

    public function test_reset_limits(): void
    {
        $hr = $this->hr();
        $own = Employee::factory()->create(['user_id' => $hr->id]);
        $boss = $this->superAdmin();
        $protected = Employee::factory()->create(['user_id' => $boss->id]);
        [, $employee] = $this->staff();

        $this->actingAs($hr);
        $this->postJson("/api/v1/employees/{$own->id}/account/password", ['method' => 'temporary'])->assertForbidden();
        $this->postJson("/api/v1/employees/{$protected->id}/account/password", ['method' => 'temporary'])->assertStatus(422);
        $this->patchJson("/api/v1/employees/{$protected->id}/account", ['account_email' => 'taken@example.com'])->assertStatus(422);
        $this->patchJson("/api/v1/employees/{$protected->id}/account/status", ['is_active' => false])->assertStatus(422);

        $this->actingAs($this->userWithRole(RoleName::HrOfficer));
        $this->postJson("/api/v1/employees/{$employee->id}/account/password", ['method' => 'temporary'])->assertForbidden();
    }

    public function test_hr_changes_the_email_and_deactivates(): void
    {
        $this->actingAs($this->hr())->postJson('/api/v1/employees', $this->payload())->assertCreated();
        $employee = Employee::firstOrFail();
        $url = "/api/v1/employees/{$employee->id}/account";

        // Nothing to sign in with if unlinked.
        $this->deleteJson($url)->assertStatus(422);
        // No address, so nowhere to send a link.
        $this->postJson("{$url}/password", ['method' => 'link'])->assertStatus(422);

        $this->patchJson($url, ['account_email' => 'New@Example.com'])->assertOk()
            ->assertJsonPath('data.account.email', 'new@example.com');
        $this->patchJson("{$url}/status", ['is_active' => false])->assertOk()
            ->assertJsonPath('data.account.state', 'deactivated');
        $this->postJson("{$url}/password", ['method' => 'temporary'])->assertStatus(422);
    }

    public function test_accounts_can_be_created_for_everyone_missing_one(): void
    {
        $first = Employee::factory()->create();
        $second = Employee::factory()->create();
        $third = Employee::factory()->create();
        $this->staff();
        $this->actingAs($this->hr());

        $this->getJson('/api/v1/employee-accounts/missing')->assertOk()->assertJsonPath('data.total', 3);

        $other = $this->staff()[0];

        $this->postJson('/api/v1/employee-accounts', ['employees' => [
            ['employee_id' => $first->id, 'email' => 'first@example.com'],
            ['employee_id' => $second->id, 'email' => ''],
            ['employee_id' => $third->id, 'email' => $other->email],
        ]])->assertOk()
            ->assertJsonPath('data.created', 2)
            ->assertJsonCount(1, 'data.credentials')
            ->assertJsonPath('data.credentials.0.sign_in', $second->employee_number)
            ->assertJsonPath('data.failed.0.employee_id', $third->id);

        $this->getJson('/api/v1/employee-accounts/missing')->assertJsonPath('data.total', 1);

        $this->actingAs($this->userWithRole(RoleName::HrOfficer))
            ->getJson('/api/v1/employee-accounts/missing')->assertForbidden();
    }

    public function test_an_administrator_resets_any_account_but_not_their_own(): void
    {
        $admin = $this->superAdmin();
        $user = $this->userWithRole(RoleName::DepartmentHead, ['password_set_at' => now()]);

        $this->actingAs($admin);
        $this->postJson("/api/v1/users/{$user->id}/password-reset", ['method' => 'temporary'])->assertOk()
            ->assertJsonPath('data.credentials.sign_in', $user->email);
        $this->getJson("/api/v1/users/{$user->id}")->assertJsonPath('data.must_change_password', true);
        $this->postJson("/api/v1/users/{$admin->id}/password-reset", ['method' => 'temporary'])->assertForbidden();
    }

    public function test_setting_a_password_from_a_link_clears_the_temporary_one(): void
    {
        [$user, $employee] = $this->staff(['password_set_at' => now()]);
        $this->actingAs($this->hr());
        $url = "/api/v1/employees/{$employee->id}/account/password";
        $this->postJson($url, ['method' => 'temporary'])->assertOk();
        $this->postJson($url, ['method' => 'link'])->assertOk();
        $token = Notification::sent($user, ResetPasswordNotification::class)->last()->token;

        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email, 'token' => $token,
            'password' => 'Chosen-Passw0rd', 'password_confirmation' => 'Chosen-Passw0rd',
        ])->assertOk();
        $this->assertFalse($user->fresh()->mustChangePassword());
    }
}
