<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\EmployeeImportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmployeeImportController extends Controller
{
    public function __construct(private readonly EmployeeImportService $imports) {}

    public function template(Request $request): Response
    {
        $this->authorize('create', Employee::class);

        return response($this->imports->template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="employee-import-template.csv"',
        ]);
    }

    /** With commit false (a preview) nothing is kept. */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Employee::class);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:2048', 'mimes:csv,txt'],
            'commit' => ['required', 'boolean'],
        ]);

        $result = $this->imports->import($request->user(), $data['file']->getRealPath(), (bool) $data['commit']);

        $message = match (true) {
            $result['imported'] => count($result['created']).' employee record(s) imported.',
            $result['error_count'] > 0 => 'Nothing was imported. Correct the problems and try again.',
            default => 'The file is ready to import.',
        };

        return ApiResponse::success($result, $message);
    }
}
