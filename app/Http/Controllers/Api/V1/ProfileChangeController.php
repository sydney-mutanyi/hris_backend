<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\ProfileChangeRequest;
use App\Services\EmployeeService;
use App\Services\ProfileChangeService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfileChangeController extends Controller
{
    public function __construct(private readonly ProfileChangeService $changes) {}

    /** Changes waiting for HR, across everyone the caller may update. */
    public function index(Request $request): JsonResponse
    {
        $this->permit(PermissionName::EmployeesViewSensitive);
        $filters = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'withdrawn'])]]);

        $page = ProfileChangeRequest::query()
            ->with('employee.department', 'employee.user', 'requester', 'decider')
            ->whereHas('employee', fn ($q) => $q->visibleTo($request->user()))
            ->where('status', $filters['status'] ?? 'pending')
            ->latest('id')->paginate(20);

        return ApiResponse::page($page, fn (ProfileChangeRequest $r) => $this->present($request, $r));
    }

    /** Changes for one person, newest first. */
    public function forEmployee(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('viewSensitive', $employee), 403);

        return ApiResponse::success(ProfileChangeRequest::with('employee.user', 'requester', 'decider')
            ->where('employee_id', $employee->id)->latest('id')->limit(10)->get()
            ->map(fn (ProfileChangeRequest $r) => $this->present($request, $r))->values());
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($employee->isOwnedBy($request->user()), 403);
        $data = $request->validate([
            'personal' => ['sometimes', 'array'],
            'personal.personal_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'personal.personal_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
            'personal.residential_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'personal.nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
            ...EmployeeService::contactRules('sometimes'),
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $change = $this->changes->submit($request->user(), $employee, $data);

        return ApiResponse::success($this->present($request, $change->load('employee.user', 'requester', 'decider')),
            'Sent to HR. Your details change once HR approves.', 201);
    }

    public function approve(Request $request, ProfileChangeRequest $profileChange): JsonResponse
    {
        abort_unless($this->changes->mayDecide($request->user(), $profileChange), 403);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);
        $change = $this->changes->approve($request->user(), $profileChange, $data['comment'] ?? null);

        return ApiResponse::success($this->present($request, $change->load('requester', 'decider')), 'Change applied.');
    }

    public function reject(Request $request, ProfileChangeRequest $profileChange): JsonResponse
    {
        abort_unless($this->changes->mayDecide($request->user(), $profileChange), 403);
        $data = $request->validate(['comment' => ['required', 'string', 'max:1000']]);
        $change = $this->changes->reject($request->user(), $profileChange, $data['comment']);

        return ApiResponse::success($this->present($request, $change->load('requester', 'decider')), 'Change declined.');
    }

    public function withdraw(Request $request, ProfileChangeRequest $profileChange): JsonResponse
    {
        abort_unless($profileChange->employee->isOwnedBy($request->user()), 403);
        $change = $this->changes->withdraw($request->user(), $profileChange);

        return ApiResponse::success($this->present($request, $change->load('requester', 'decider')), 'Change withdrawn.');
    }

    private function present(Request $request, ProfileChangeRequest $r): array
    {
        $user = $request->user();
        $pending = $r->status === 'pending';

        return [
            'id' => $r->id,
            'reference' => $r->reference(),
            'employee' => [
                'id' => $r->employee->id, 'reference' => $r->employee->reference(), 'full_name' => $r->employee->full_name,
                'employee_number' => $r->employee->employee_number,
                'department' => $r->employee->relationLoaded('department') ? $r->employee->department->name : null,
            ],
            'changes' => $r->changes,
            'previous' => $r->previous,
            'fields' => ProfileChangeRequest::FIELDS,
            'note' => $r->note,
            'status' => $r->status,
            'requested_by' => $r->requester?->name,
            'requested_at' => $r->created_at->toIso8601String(),
            'decided_by' => $r->decider?->name,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'decision_comment' => $r->decision_comment,
            'abilities' => [
                'decide' => $pending && $this->changes->mayDecide($user, $r),
                'withdraw' => $pending && $r->employee->isOwnedBy($user),
            ],
        ];
    }
}
