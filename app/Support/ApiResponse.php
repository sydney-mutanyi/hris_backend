<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/** The single response envelope used by every endpoint. */
class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }

    public static function paginated(AnonymousResourceCollection $collection): JsonResponse
    {
        /** @var LengthAwarePaginator $page */
        $page = $collection->resource;

        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => $collection->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /** A page of records, each shaped by the callback. */
    public static function page(\Illuminate\Contracts\Pagination\LengthAwarePaginator $page, callable $present): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => array_values(array_map($present, $page->items())),
            'meta' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public static function error(string $message, int $status, ?array $errors = null, array $headers = []): JsonResponse
    {
        $body = ['success' => false, 'message' => $message];

        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status, $headers);
    }
}
