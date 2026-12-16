<?php

namespace App\Http\Controllers;

use App\Enums\PermissionName;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    use AuthorizesRequests;

    /** Rejects the request unless the user holds at least one of the permissions. */
    protected function permit(PermissionName ...$permissions): void
    {
        abort_unless(request()->user()->canAny(array_map(fn (PermissionName $p) => $p->value, $permissions)), 403);
    }
}
