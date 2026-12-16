<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    private const NEW = 'Brand-New-Passw0rd';

    private function resetWith(User $user, string $token, string $password = self::NEW)
    {
        return $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    private function addSession(User $user, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
        ]);
    }

    public function test_forgot_password_answers_the_same_for_every_address(): void
    {
        Notification::fake();
        $user = $this->userWithRole();
        $inactive = User::factory()->inactive()->create();

        $messages = collect([$user->email, $inactive->email, 'nobody@example.com'])->map(
            fn ($email) => $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertOk()->json()
        );

        $this->assertCount(1, $messages->unique());
        Notification::assertSentTo($user, ResetPasswordNotification::class);
        Notification::assertNotSentTo($inactive, ResetPasswordNotification::class);
    }

    public function test_the_emailed_link_points_at_the_frontend_and_keeps_the_token_out_of_the_query(): void
    {
        $user = $this->userWithRole();
        $url = (new ResetPasswordNotification('abc'))->toMail($user)->actionUrl;

        $this->assertStringStartsWith('http://localhost:5173/reset-password#token=abc', $url);
    }

    public function test_a_valid_token_sets_the_password_once_and_ends_sessions(): void
    {
        $user = $this->userWithRole();
        $this->addSession($user, 'old-session');
        $token = Password::broker('users')->createToken($user);

        $this->resetWith($user, $token)->assertOk();

        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'old-session']);
        $this->resetWith($user, $token, 'Another-Passw0rd1')->assertStatus(422);
    }

    public function test_an_invitation_token_works_for_three_days_only(): void
    {
        $user = $this->userWithRole(attributes: ['password_set_at' => null]);
        $token = Password::broker('invitations')->createToken($user);

        $this->travel(2)->days();
        $this->resetWith($user, $token)->assertOk();
        $this->assertNotNull($user->fresh()->password_set_at);

        $late = $this->userWithRole(attributes: ['password_set_at' => null]);
        $lateToken = Password::broker('invitations')->createToken($late);
        $this->travel(4)->days();
        $this->resetWith($late, $lateToken)->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_expired_wrong_and_deactivated_resets_are_refused(): void
    {
        $user = $this->userWithRole();
        $token = Password::broker('users')->createToken($user);

        $this->resetWith($user, 'wrong-token')->assertStatus(422);

        $user->forceFill(['is_active' => false])->save();
        $this->resetWith($user, $token)->assertStatus(422);

        $user->forceFill(['is_active' => true])->save();
        $this->travel(61)->minutes();
        $this->resetWith($user, $token)->assertStatus(422);

        $this->assertTrue(Hash::check(UserFactory::PASSWORD, $user->fresh()->password));
    }

    public function test_weak_or_unconfirmed_passwords_are_refused(): void
    {
        $user = $this->userWithRole();
        $token = Password::broker('users')->createToken($user);

        $this->resetWith($user, $token, 'short')->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => self::NEW, 'password_confirmation' => 'different',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_changing_a_password_needs_the_current_one(): void
    {
        $user = $this->userWithRole();

        $this->actingAs($user)->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong',
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');
    }

    public function test_changing_a_password_signs_out_other_devices(): void
    {
        $user = $this->userWithRole();
        $this->addSession($user, 'other-device');

        $this->actingAs($user)->putJson('/api/v1/auth/password', [
            'current_password' => UserFactory::PASSWORD,
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertOk();

        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_changed']);
    }

    public function test_invitations_are_only_sent_to_accounts_without_a_password(): void
    {
        Notification::fake();
        $admin = $this->superAdmin();
        $pending = $this->userWithRole(attributes: ['password_set_at' => null]);
        $established = $this->userWithRole();

        $this->actingAs($admin)->postJson("/api/v1/users/{$pending->id}/invitation")->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/users/{$established->id}/invitation")->assertStatus(422);

        Notification::assertSentTo($pending, InvitationNotification::class);
        Notification::assertNotSentTo($established, InvitationNotification::class);
    }
}
