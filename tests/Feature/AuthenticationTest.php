<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    private function login(User $user, ?string $password = null)
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => $password ?? UserFactory::PASSWORD,
        ]);
    }

    public function test_a_user_can_sign_in_and_read_their_profile(): void
    {
        $user = $this->userWithRole();

        $this->login($user)->assertOk()
            ->assertJsonStructure(['success', 'message', 'data' => ['id', 'name', 'email', 'roles', 'permissions', 'organisation']])
            ->assertJsonPath('data.roles', ['Employee'])
            ->assertJsonMissingPath('data.password');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'user_id' => $user->id]);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.email', $user->email);
    }

    public function test_wrong_password_unknown_email_and_deactivated_account_look_identical(): void
    {
        $user = $this->userWithRole();
        $inactive = User::factory()->inactive()->create();

        $responses = [
            $this->login($user, 'wrong-password'),
            $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'x']),
            $this->login($inactive),
        ];

        foreach ($responses as $response) {
            $response->assertStatus(422)->assertExactJson([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => ['email' => ['These credentials do not match our records.']],
            ]);
        }

        $this->assertGuest('web');
        $this->assertSame(3, AuditLog::where('action', 'auth.login_failed')->count());
        $this->assertStringNotContainsString('wrong-password', AuditLog::all()->toJson());
    }

    public function test_login_requires_both_fields(): void
    {
        $this->postJson('/api/v1/auth/login')->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_repeated_attempts_are_throttled(): void
    {
        $user = $this->userWithRole();

        foreach (range(1, 5) as $_) {
            $this->login($user, 'wrong')->assertStatus(422);
        }

        $this->login($user)->assertStatus(429)->assertJsonPath('success', false)->assertHeader('Retry-After');
    }

    public function test_login_is_refused_from_an_unknown_origin(): void
    {
        $user = $this->userWithRole();

        $this->withHeader('Origin', 'https://evil.example')->login($user)->assertForbidden();
    }

    public function test_protected_routes_reject_guests_with_the_error_envelope(): void
    {
        foreach (['/api/v1/auth/me', '/api/v1/users', '/api/v1/roles', '/api/v1/permissions', '/api/v1/dashboard'] as $url) {
            $this->getJson($url)->assertUnauthorized()
                ->assertExactJson(['success' => false, 'message' => 'Please sign in to continue.']);
        }
    }

    public function test_logout_ends_the_session(): void
    {
        $user = $this->userWithRole();
        $this->login($user)->assertOk();

        $this->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_a_deactivated_user_is_rejected_on_the_next_request(): void
    {
        $user = $this->userWithRole();
        $this->actingAs($user)->getJson('/api/v1/auth/me')->assertOk();

        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user->fresh())->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_unknown_routes_and_wrong_methods_use_the_envelope(): void
    {
        $this->getJson('/api/v1/nothing')->assertNotFound()->assertJsonPath('success', false)->assertJsonMissingPath('trace');
        $this->getJson('/api/v1/auth/login')->assertStatus(405)->assertJsonPath('success', false);
    }

    public function test_server_errors_do_not_leak_details(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/v1/boom', fn () => throw new \RuntimeException('secret detail'));

        $this->getJson('/api/v1/boom')->assertStatus(500)
            ->assertExactJson(['success' => false, 'message' => 'Something went wrong. Please try again.']);
    }

    public function test_responses_carry_security_headers(): void
    {
        $response = $this->actingAs($this->userWithRole())->getJson('/api/v1/auth/me');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_people_can_rename_themselves_but_not_change_email_or_status(): void
    {
        $user = $this->userWithRole();

        $this->actingAs($user)->putJson('/api/v1/auth/profile', [
            'name' => 'New Name', 'email' => 'other@example.com', 'is_active' => false,
        ])->assertOk()->assertJsonPath('data.name', 'New Name');

        $fresh = $user->fresh();
        $this->assertSame($user->email, $fresh->email);
        $this->assertTrue($fresh->is_active);
    }

    public function test_audit_entries_cannot_be_changed_or_deleted(): void
    {
        $this->login($this->userWithRole())->assertOk();

        $this->expectException(\LogicException::class);
        AuditLog::firstOrFail()->delete();
    }
}
