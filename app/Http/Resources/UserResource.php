<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $actor = $request->user();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'employee_number' => $this->resource->employee?->employee_number,
            'must_change_password' => $this->resource->mustChangePassword(),
            'is_active' => $this->is_active,
            'invitation_pending' => $this->password_set_at === null,
            'roles' => $this->roles->pluck('name')->values(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            // What the signed-in user may do with this record.
            'abilities' => [
                'update' => $actor->can('update', $this->resource),
                'update_status' => $actor->can('updateStatus', $this->resource),
                'assign_roles' => $actor->can('assignRoles', $this->resource),
                'invite' => $actor->can('invite', $this->resource),
                'reset_password' => $actor->can('resetPassword', $this->resource),
            ],
        ];
    }
}
