<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;

class RolePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(PermissionName::RolesView->value);
    }

    /** Super Administrator always holds everything and cannot be edited. */
    public function update(User $actor, Role $role): bool
    {
        return $actor->can(PermissionName::RolesManage->value)
            && $role->name !== RoleName::SuperAdministrator->value;
    }
}
