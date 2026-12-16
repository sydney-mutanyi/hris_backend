<?php

namespace Tests;

use App\Enums\RoleName;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Runs before RefreshDatabase wipes anything. */
    protected function beforeRefreshingDatabase(): void
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (! app()->environment('testing') || ! str_ends_with($database, '_testing')) {
            throw new RuntimeException("Refusing to run tests against database [{$database}].");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        // Requests are treated as coming from the SPA, so sessions apply.
        $this->withHeader('Origin', 'http://localhost:5173');
    }

    protected function userWithRole(RoleName $role = RoleName::Employee, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role->value);

        return $user;
    }

    protected function superAdmin(array $attributes = []): User
    {
        return $this->userWithRole(RoleName::SuperAdministrator, $attributes);
    }
}
