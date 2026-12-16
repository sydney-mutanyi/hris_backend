<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\EmployeeAccountService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Accounts for many employees at once. One person's account is handled with their record. */
class EmployeeAccountController extends Controller
{
    /** Kept small: every password is hashed during the request. */
    private const BATCH = 50;

    public function __construct(private readonly EmployeeAccountService $accounts) {}

    public function missing(Request $request): JsonResponse
    {
        $this->ensureAllowed($request);
        $query = $this->accounts->missing($request->user());

        return ApiResponse::success([
            'total' => (clone $query)->count(),
            'employees' => $query->with('department')->limit(self::BATCH)->get()->map(fn (Employee $e) => [
                'id' => $e->id,
                'employee_number' => $e->employee_number,
                'full_name' => $e->full_name,
                'department' => $e->department?->name,
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureAllowed($request);

        if (is_array($request->input('employees'))) {
            $request->merge(['employees' => array_map(
                fn ($row) => is_array($row) && is_string($row['email'] ?? null)
                    ? [...$row, 'email' => mb_strtolower(trim($row['email'])) ?: null]
                    : $row,
                $request->input('employees'),
            )]);
        }

        $data = $request->validate([
            'employees' => ['required', 'array', 'min:1', 'max:'.self::BATCH],
            'employees.*.employee_id' => ['required', 'integer', 'distinct'],
            'employees.*.email' => ['nullable', 'email', 'max:255', 'distinct'],
        ]);

        $result = $this->accounts->createMissing($request->user(), array_values($data['employees']));

        return ApiResponse::success($result, "{$result['created']} account(s) created.");
    }

    private function ensureAllowed(Request $request): void
    {
        abort_unless($request->user()->can(PermissionName::EmployeesCreateAccount->value), 403);
    }
}
