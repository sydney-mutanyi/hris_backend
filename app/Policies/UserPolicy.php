<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(PermissionName::UsersView->value);
    }

    public function view(User $actor, User $target): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->can(PermissionName::UsersCreate->value);
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->can(PermissionName::UsersUpdate->value) && $actor->canManage($target);
    }

    public function updateStatus(User $actor, User $target): bool
    {
        return ! $actor->is($target) && $this->update($actor, $target);
    }

    public function assignRoles(User $actor, User $target): bool
    {
        return ! $actor->is($target)
            && $actor->can(PermissionName::UsersAssignRoles->value)
            && $actor->canManage($target);
    }

    /** Own passwords are changed on the profile page, which asks for the current one. */
    public function resetPassword(User $actor, User $target): bool
    {
        return ! $actor->is($target) && $this->update($actor, $target);
    }

    public function invite(User $actor, User $target): bool
    {
        return $this->create($actor) && $actor->canManage($target);
    }
}
