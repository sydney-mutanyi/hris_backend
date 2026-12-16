<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects a deactivated account on its next request, and holds an account with
 * a temporary password to the few routes needed to replace it.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->is_active) {
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
            }

            throw new AuthenticationException;
        }

        if ($request->user()?->mustChangePassword()
            && ! $request->is('api/v1/auth/me', 'api/v1/auth/logout', 'api/v1/auth/password')) {
            return ApiResponse::error('Choose a new password before continuing.', 403);
        }

        return $next($request);
    }
}
