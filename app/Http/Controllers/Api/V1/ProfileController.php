<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\MeResource;
use App\Services\UserService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    public function update(UpdateProfileRequest $request, UserService $users): JsonResponse
    {
        $user = $users->update($request->user(), $request->validated());

        return ApiResponse::success(MeResource::make($user), 'Profile updated.');
    }
}
