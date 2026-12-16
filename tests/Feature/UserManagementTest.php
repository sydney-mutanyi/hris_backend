<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Services\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    public static function unprivilegedRoles(): array
    {
        return collect(RoleName::cases())
            ->reject(fn ($r) => $r === RoleName::SuperAdministrator)
            ->mapWithKeys(fn ($r) => [$r->value => [$r]])->all();
    }

    #[DataProvider('unprivilegedRoles')]
    public function test_other_roles_cannot_reach_user_or_role_administration(RoleName $role): void
    {
        $actor = $this->userWithRole($role);
        $target = $this->userWithRole();
        $roleId = Role::findByName(RoleName::Supervisor->value)->id;
        $this->actingAs($actor);

        $this->getJson('/api/v1/users')->assertForbidden();
        $this->getJson("/api/v1/users/{$target->id}")->assertForbidden();
        $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@example.com'])->assertForbidden();
        $this->putJson("/api/v1/users/{$target->id}", ['name' => 'B', 'email' => 'b@example.com'])->assertForbidden();
        $this->patchJson("/api/v1/users/{$target->id}/status", ['is_active' => false])->assertForbidden();
        $this->putJson("/api/v1/users/{$actor->id}/roles", ['roles' => ['Super Administrator']])->assertForbidden();
        $this->postJson("/api/v1/users/{$target->id}/invitation")->assertForbidden();
        $this->getJson('/api/v1/roles')->assertForbidden();
        $this->getJson('/api/v1/permissions')->assertForbidden();
        $this->putJson("/api/v1/roles/{$roleId}/permissions", ['permissions' => ['users.view']])->assertForbidden();

        $this->assertFalse($actor->fresh()->isSuperAdministrator());
    }

    public function test_an_administrator_creates_an_account_with_the_basic_role_and_an_invitation(): void
    {
        Notification::fake();

        $response = $this->actingAs($this->superAdmin())->postJson('/api/v1/users', [
            'name' => 'Jane Doe', 'email' => '  Jane@Example.COM ',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.email', 'jane@example.com')
            ->assertJsonPath('data.roles', ['Employee'])
            ->assertJsonPath('data.invitation_pending', true)
            ->assertJsonMissingPath('data.password');

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        Notification::assertSentTo($user, InvitationNotification::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.created', 'auditable_id' => $user->id]);
    }

    public function test_creation_is_validated(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->postJson('/api/v1/users', [
            'name' => '', 'email' => $admin->email, 'roles' => ['Wizard'],
        ])->assertStatus(422)->assertJsonValidationErrors(['name', 'email', 'roles.0']);
    }

    public function test_listing_supports_search_filters_sorting_and_pagination(): void
    {
        $admin = $this->superAdmin(['name' => 'Aaron Admin', 'email' => 'admin@corp.test']);
        $this->userWithRole(RoleName::Supervisor, ['name' => 'Beth Brown', 'email' => 'beth@corp.test']);
        $this->userWithRole(attributes: ['name' => 'Carl Cole', 'email' => 'carl@corp.test', 'is_active' => false]);
        $this->actingAs($admin);

        $this->getJson('/api/v1/users?per_page=2')->assertOk()
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2])
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/users?search=beth')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/users?search=%25')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/users?role=Supervisor')->assertJsonPath('data.0.name', 'Beth Brown');
        $this->getJson('/api/v1/users?is_active=0')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Carl Cole');
        $this->getJson('/api/v1/users?sort=-name')->assertJsonPath('data.0.name', 'Carl Cole');
        $this->getJson('/api/v1/users?sort=password')->assertStatus(422);
        $this->getJson('/api/v1/users?per_page=1000')->assertStatus(422);
    }

    public function test_a_missing_user_is_not_found(): void
    {
        $this->actingAs($this->superAdmin())->getJson('/api/v1/users/999999')
            ->assertNotFound()->assertJsonPath('message', 'The requested record was not found.');
    }

    public function test_an_account_can_be_edited_deactivated_and_reactivated(): void
    {
        $user = $this->userWithRole();
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/v1/users/{$user->id}", ['name' => 'Renamed', 'email' => 'new@example.com'])
            ->assertOk()->assertJsonPath('data.email', 'new@example.com');
        $this->patchJson("/api/v1/users/{$user->id}/status", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson("/api/v1/users/{$user->id}/status", ['is_active' => true])
            ->assertOk()->assertJsonPath('data.is_active', true);

        foreach (['user.updated', 'user.deactivated', 'user.activated'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'auditable_id' => $user->id]);
        }
    }

    public function test_roles_can_be_assigned_and_the_change_is_audited(): void
    {
        $user = $this->userWithRole();

        $this->actingAs($this->superAdmin())
            ->putJson("/api/v1/users/{$user->id}/roles", ['roles' => ['Employee', 'HR Officer']])
            ->assertOk()->assertJsonCount(2, 'data.roles');

        $this->assertTrue($user->fresh()->hasRole('HR Officer'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.roles_changed', 'auditable_id' => $user->id]);
    }

    public function test_nobody_can_deactivate_themselves_or_change_their_own_roles(): void
    {
        $admin = $this->superAdmin();
        $this->superAdmin();
        $this->actingAs($admin);

        $this->patchJson("/api/v1/users/{$admin->id}/status", ['is_active' => false])->assertForbidden();
        $this->putJson("/api/v1/users/{$admin->id}/roles", ['roles' => ['Employee']])->assertForbidden();
    }

    public function test_one_active_super_administrator_always_remains(): void
    {
        $first = $this->superAdmin();
        $second = $this->superAdmin();

        $this->actingAs($first)->patchJson("/api/v1/users/{$second->id}/status", ['is_active' => false])->assertOk();

        // Reached through the service, since no other administrator may act.
        $this->expectException(ValidationException::class);
        app(UserService::class)->setActive($first, false);
    }

    public function test_the_last_active_super_administrator_cannot_lose_the_role(): void
    {
        $only = $this->superAdmin();

        $this->expectException(ValidationException::class);
        app(UserService::class)->syncRoles($only, $only, ['Employee']);
    }

    public function test_a_delegated_administrator_cannot_exceed_their_own_authority(): void
    {
        // HR Administrator is granted account management, but not role management.
        Role::findByName(RoleName::HrAdministrator->value)->syncPermissions([
            PermissionName::UsersView->value, PermissionName::UsersCreate->value,
            PermissionName::UsersUpdate->value, PermissionName::UsersAssignRoles->value,
        ]);
        Role::findByName(RoleName::Supervisor->value)->syncPermissions([PermissionName::RolesManage->value]);

        $delegate = $this->userWithRole(RoleName::HrAdministrator);
        $super = $this->superAdmin();
        $employee = $this->userWithRole();
        $this->actingAs($delegate);

        // Cannot touch a more powerful account.
        $this->putJson("/api/v1/users/{$super->id}", ['name' => 'X', 'email' => 'takeover@example.com'])->assertForbidden();
        $this->patchJson("/api/v1/users/{$super->id}/status", ['is_active' => false])->assertForbidden();
        $this->putJson("/api/v1/users/{$super->id}/roles", ['roles' => ['Employee']])->assertForbidden();

        // Cannot hand out authority they do not hold.
        foreach (['Super Administrator', 'Supervisor'] as $role) {
            $this->putJson("/api/v1/users/{$employee->id}/roles", ['roles' => [$role]])
                ->assertStatus(422)->assertJsonValidationErrors('roles');
            $this->postJson('/api/v1/users', ['name' => 'N', 'email' => 'n@example.com', 'roles' => [$role]])
                ->assertStatus(422)->assertJsonValidationErrors('roles');
        }

        $this->assertDatabaseMissing('users', ['email' => 'n@example.com']);

        // But can manage ordinary accounts.
        $this->putJson("/api/v1/users/{$employee->id}/roles", ['roles' => ['Finance Officer']])->assertOk();
    }

    public function test_creating_with_extra_roles_needs_the_assignment_permission(): void
    {
        Role::findByName(RoleName::HrOfficer->value)->syncPermissions([PermissionName::UsersCreate->value]);
        $this->actingAs($this->userWithRole(RoleName::HrOfficer));

        $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@example.com', 'roles' => ['Supervisor']])->assertForbidden();
        $this->postJson('/api/v1/users', ['name' => 'B', 'email' => 'b@example.com'])->assertCreated();
    }

    public function test_role_permissions_can_be_changed_except_for_super_administrator(): void
    {
        $this->actingAs($this->superAdmin());
        $hr = Role::findByName(RoleName::HrAdministrator->value);
        $super = Role::findByName(RoleName::SuperAdministrator->value);

        $this->getJson('/api/v1/roles')->assertOk()->assertJsonCount(7, 'data');
        $this->getJson('/api/v1/permissions')->assertOk()->assertJsonCount(count(PermissionName::cases()), 'data');
        $this->putJson("/api/v1/roles/{$hr->id}/permissions", ['permissions' => ['users.view']])
            ->assertOk()->assertJsonPath('data.permissions', ['users.view']);
        $this->putJson("/api/v1/roles/{$hr->id}/permissions", ['permissions' => []])->assertOk();
        $this->putJson("/api/v1/roles/{$hr->id}/permissions", ['permissions' => ['nope']])->assertStatus(422);
        $this->putJson("/api/v1/roles/{$super->id}/permissions", ['permissions' => []])->assertForbidden();

        $this->assertDatabaseHas('audit_logs', ['action' => 'role.permissions_changed']);
    }

    public function test_a_delegated_role_manager_cannot_grant_what_they_lack(): void
    {
        Role::findByName(RoleName::HrAdministrator->value)
            ->syncPermissions([PermissionName::RolesManage->value, PermissionName::RolesView->value]);
        $own = Role::findByName(RoleName::HrAdministrator->value);

        $this->actingAs($this->userWithRole(RoleName::HrAdministrator))
            ->putJson("/api/v1/roles/{$own->id}/permissions", [
                'permissions' => ['roles.manage', 'roles.view', 'users.update'],
            ])->assertStatus(422)->assertJsonValidationErrors('permissions');
    }

    public function test_dashboard_counts_are_real_and_hidden_without_permission(): void
    {
        $admin = $this->superAdmin();
        User::factory()->inactive()->create();
        $this->userWithRole(attributes: ['password_set_at' => null]);

        $this->actingAs($admin)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.accounts.total', 3)
            ->assertJsonPath('data.accounts.active', 2)
            ->assertJsonPath('data.accounts.inactive', 1)
            ->assertJsonPath('data.accounts.invitation_pending', 1);

        $this->actingAs($this->userWithRole())->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.accounts', null);
    }

    public function test_seeding_again_keeps_administrator_changes(): void
    {
        Role::findByName(RoleName::HrAdministrator->value)->syncPermissions(['users.view']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(7, Role::count());
        $this->assertTrue(Role::findByName(RoleName::HrAdministrator->value)->hasPermissionTo('users.view'));
    }

    public function test_the_console_command_creates_a_super_administrator(): void
    {
        $this->artisan('hris:create-admin')
            ->expectsQuestion('Full name', 'First Admin')
            ->expectsQuestion('Email address', 'first@example.com')
            ->expectsQuestion('Password (at least 10 characters, upper and lower case, and a number)', 'Str0ng-Passphrase')
            ->expectsQuestion('Repeat password', 'Str0ng-Passphrase')
            ->assertSuccessful();

        $this->assertTrue(User::where('email', 'first@example.com')->firstOrFail()->isSuperAdministrator());
    }
}
