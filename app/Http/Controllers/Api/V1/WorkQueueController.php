<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WorkQueueService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What is waiting for the signed-in person to act on for others. Empty for staff with no such duties. */
class WorkQueueController extends Controller
{
    public function __invoke(Request $request, WorkQueueService $queue): JsonResponse
    {
        return ApiResponse::success($queue->for($request->user(), countOnly: $request->boolean('count')));
    }
}
