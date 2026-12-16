<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\MeResource;
use App\Models\Employee;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function login(LoginRequest $request): JsonResponse
    {
        // Sessions exist only for the configured frontend origins.
        abort_unless($request->hasSession(), 403);

        $guard = Auth::guard('web');
        $name = trim($request->validated('email'));
        $credentials = [
            'password' => $request->validated('password'),
            'is_active' => true,
            // Anything without an @ is taken as an employee number.
            ...str_contains($name, '@')
                ? ['email' => $name]
                : ['id' => Employee::where('employee_number', $name)->value('user_id') ?? 0],
        ];

        if (! $guard->attempt($credentials, $request->boolean('remember'))) {
            $this->audit->record('auth.login_failed', new: ['email' => $request->validated('email')]);

            // Same message for unknown, wrong password and deactivated.
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        $user = $guard->user();

        // Said only to someone who knew the password, so it reveals nothing.
        if ($user->temporary_password_expires_at?->isPast()) {
            $guard->logout();
            $this->audit->record('auth.login_failed', $user, new: ['reason' => 'temporary password expired']);

            throw ValidationException::withMessages([
                'email' => ['This temporary password has expired. Ask HR or an administrator for a new one.'],
            ]);
        }

        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, actor: $user);

        return ApiResponse::success(MeResource::make($user), 'Signed in successfully.');
    }

    public function logout(Request $request): JsonResponse
    {
        $this->audit->record('auth.logout', $request->user());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::success(message: 'Signed out successfully.');
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(MeResource::make($request->user()));
    }
}
