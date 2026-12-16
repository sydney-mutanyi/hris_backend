<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Roles\UpdateRolePermissionsRequest;
use App\Http\Resources\RoleResource;
use App\Models\Role;
use App\Services\RoleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    /** A small fixed set, so it is returned unpaginated. */
    public function index(Request $request): JsonResponse
    {
        // People who view or assign accounts also need the list of role names.
        abort_unless($request->user()->canAny([
            PermissionName::RolesView->value,
            PermissionName::UsersView->value,
            PermissionName::UsersAssignRoles->value,
        ]), 403);

        $roles = Role::with('permissions')->withCount('users')->orderBy('id')->get();

        return ApiResponse::success(RoleResource::collection($roles));
    }

    public function permissions(): JsonResponse
    {
        $this->authorize('viewAny', Role::class);

        return ApiResponse::success(array_map(
            fn (PermissionName $p) => ['name' => $p->value, 'label' => $p->label()],
            PermissionName::cases(),
        ));
    }

    public function updatePermissions(UpdateRolePermissionsRequest $request, Role $role, RoleService $roles): JsonResponse
    {
        $role = $roles->syncPermissions($request->user(), $role, $request->validated('permissions'));

        return ApiResponse::success(RoleResource::make($role->loadCount('users')), 'Permissions updated.');
    }
}
