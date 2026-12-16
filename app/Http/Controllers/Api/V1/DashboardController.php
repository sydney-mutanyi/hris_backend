<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\DashboardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $dashboard): JsonResponse
    {
        $user = $request->user();

        $data = [
            'recent_activity' => AuditLog::where('user_id', $user->id)
                ->latest('id')->limit(8)->get()
                ->map(fn (AuditLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'ip_address' => $log->ip_address,
                    'created_at' => $log->created_at->toIso8601String(),
                ]),
            // Present only for people who may see user accounts.
            'accounts' => null,
        ];

        if ($user->can(PermissionName::UsersView->value)) {
            $data['accounts'] = [
                'total' => User::count(),
                'active' => User::where('is_active', true)->count(),
                'inactive' => User::where('is_active', false)->count(),
                'invitation_pending' => User::where('is_active', true)->whereNull('password_set_at')->count(),
                'by_role' => Role::withCount('users')->orderBy('id')->get()
                    ->map(fn (Role $role) => ['role' => $role->name, 'count' => $role->users_count]),
            ];
        }

        $data['organisation'] = $dashboard->organisation($user);
        $data['team'] = $dashboard->team($user);
        $data['personal'] = $dashboard->personal($user);

        return ApiResponse::success($data);
    }
}
