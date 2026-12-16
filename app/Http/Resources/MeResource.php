<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\Branding;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class MeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'sign_in' => $this->resource->signInName(),
            'must_change_password' => $this->resource->mustChangePassword(),
            'is_active' => $this->is_active,
            'employee_id' => $this->employee?->id,
            'roles' => $this->roles->pluck('name')->values(),
            'permissions' => $this->getAllPermissions()->pluck('name')->sort()->values(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'organisation' => [
                'name' => app(Branding::class)->name(),
                'timezone' => config('app.org_timezone'),
            ],
        ];
    }
}
