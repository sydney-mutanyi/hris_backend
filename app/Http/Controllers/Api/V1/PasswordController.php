<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Services\PasswordService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class PasswordController extends Controller
{
    public function __construct(private readonly PasswordService $passwords) {}

    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $this->passwords->sendResetLink($request->validated('email'));

        return ApiResponse::success(message: 'If an active account uses that address, a reset link will be emailed to it.');
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $this->passwords->reset($request->validated());

        return ApiResponse::success(message: 'Your password has been set. You can now sign in.');
    }

    public function change(ChangePasswordRequest $request): JsonResponse
    {
        $this->passwords->change(
            $request->user(),
            $request->validated('password'),
            $request->hasSession() ? $request->session()->getId() : null,
        );

        return ApiResponse::success(message: 'Password changed. Other devices have been signed out.');
    }
}
