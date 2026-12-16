<?php

namespace Database\Seeders;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Safe to run repeatedly. Default roles are granted a permission only when it
 * is first created, so later changes by administrators are kept.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (RoleName::cases() as $role) {
            Role::findOrCreate($role->value, 'web');
        }

        foreach (PermissionName::cases() as $name) {
            if (Permission::query()->where('name', $name->value)->where('guard_name', 'web')->exists()) {
                continue;
            }

            $permission = Permission::create(['name' => $name->value, 'guard_name' => 'web']);

            foreach ($name->defaultRoles() as $role) {
                Role::findByName($role->value, 'web')->givePermissionTo($permission);
            }
        }

        Role::findByName(RoleName::SuperAdministrator->value, 'web')->syncPermissions(array_values(array_map(
            fn (PermissionName $p) => $p->value,
            array_filter(PermissionName::cases(), fn (PermissionName $p) => ! $p->isRestrictedFromSuperAdministrator()),
        )));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
