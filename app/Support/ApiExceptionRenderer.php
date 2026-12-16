<?php

namespace App\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Maps every API failure to the error envelope without leaking internals. */
class ApiExceptionRenderer
{
    public static function render(Throwable $e): JsonResponse
    {
        if ($e instanceof ValidationException) {
            return ApiResponse::error('Validation failed', $e->status, $e->errors());
        }

        if ($e instanceof AuthenticationException) {
            return ApiResponse::error('Please sign in to continue.', 401);
        }

        // Laravel has already turned authorization, missing model and CSRF
        // exceptions into HTTP exceptions by the time they arrive here.
        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

        $message = match ($status) {
            403 => 'You are not allowed to perform this action.',
            404 => 'The requested record was not found.',
            405 => 'This method is not allowed.',
            413 => 'The upload is too large.',
            419 => 'Your session has expired. Refresh and try again.',
            429 => 'Too many attempts. Please wait and try again.',
            503 => 'The system is temporarily unavailable.',
            default => $status >= 500 ? 'Something went wrong. Please try again.' : 'The request could not be processed.',
        };

        return ApiResponse::error(
            $message,
            $status,
            headers: $e instanceof HttpExceptionInterface ? $e->getHeaders() : [],
        );
    }
}
