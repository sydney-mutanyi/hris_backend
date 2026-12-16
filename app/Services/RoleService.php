<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoleService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param list<string> $permissions */
    public function syncPermissions(User $actor, Role $role, array $permissions): Role
    {
        return DB::transaction(function () use ($actor, $role, $permissions) {
            $current = $role->permissions()->pluck('name')->all();
            $changed = collect(array_diff($permissions, $current))->merge(array_diff($current, $permissions));

            if (! $actor->isSuperAdministrator()
                && $changed->diff($actor->getAllPermissions()->pluck('name'))->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'permissions' => ['You can only grant or remove permissions that you hold.'],
                ]);
            }

            $role->syncPermissions($permissions);
            $this->audit->record('role.permissions_changed', $role,
                ['permissions' => $current], ['permissions' => $permissions]);

            return $role->load('permissions');
        });
    }
}
