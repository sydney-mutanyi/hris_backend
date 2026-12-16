<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Designation;
use App\Services\AuditLogger;
use App\Services\DepartmentService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Departments and designations. Both are small reference lists, so they are
 * returned whole with optional filtering rather than paginated.
 */
class DepartmentController extends Controller
{
    public function __construct(
        private readonly DepartmentService $departments,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->allow($request, PermissionName::DepartmentsView);

        $user = $request->user();
        $all = $user->can(PermissionName::EmployeesViewAll->value);
        $headed = $user->employee
            ? Department::withDescendants(Department::where('head_employee_id', $user->employee->id)->pluck('id')->all())
            : [];

        $departments = Department::query()
            ->with(['parent', 'head'])
            ->withCount(['employees' => fn ($q) => $q->whereIn('employment_status', EmploymentStatus::currentValues())])
            ->orderBy('name')->get()
            ->map(fn (Department $d) => $this->present(
                $d,
                // Headcount is shown for all departments only to HR.
                $all || in_array($d->id, $headed, true),
            ));

        return ApiResponse::success($departments);
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow($request, PermissionName::DepartmentsManage);
        $department = $this->departments->save(new Department, $this->validated($request));

        return ApiResponse::success($this->reload($department), 'Department created.', 201);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $this->allow($request, PermissionName::DepartmentsManage);
        $department = $this->departments->save($department, $this->validated($request, $department));

        return ApiResponse::success($this->reload($department), 'Department updated.');
    }

    public function updateStatus(Request $request, Department $department): JsonResponse
    {
        $this->allow($request, PermissionName::DepartmentsManage);
        $request->validate(['is_active' => ['required', 'boolean']]);
        $department = $this->departments->setActive($department, $request->boolean('is_active'));

        return ApiResponse::success($this->reload($department),
            $department->is_active ? 'Department activated.' : 'Department deactivated.');
    }

    public function designations(Request $request): JsonResponse
    {
        $this->allow($request, PermissionName::DepartmentsView);

        $designations = Designation::with('department')->orderBy('title')->get()
            ->map(fn (Designation $d) => $this->presentDesignation($d));

        return ApiResponse::success($designations);
    }

    public function storeDesignation(Request $request): JsonResponse
    {
        $this->allow($request, PermissionName::DesignationsManage);

        return $this->saveDesignation($request, new Designation, 'Designation created.', 201);
    }

    public function updateDesignation(Request $request, Designation $designation): JsonResponse
    {
        $this->allow($request, PermissionName::DesignationsManage);

        return $this->saveDesignation($request, $designation, 'Designation updated.');
    }

    private function saveDesignation(Request $request, Designation $designation, string $message, int $status = 200): JsonResponse
    {
        $data = $request->validate([
            'title' => [
                'required', 'string', 'max:150',
                Rule::unique('designations', 'title')
                    ->where(fn ($q) => $q->where('department_id', $request->input('department_id')))
                    ->ignore($designation->exists ? $designation : null),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($designation, $data) {
            $creating = ! $designation->exists;
            // is_active is not mass assignable, so it is set separately below.
            $designation->fill(array_diff_key($data, ['is_active' => true]));

            if (array_key_exists('is_active', $data)) {
                $designation->is_active = (bool) $data['is_active'];
            }

            // Narrowing to a department must not strand employees elsewhere.
            if (! $creating && $designation->isDirty('department_id') && $designation->department_id !== null
                && $designation->employees()->where('department_id', '!=', $designation->department_id)->exists()) {
                throw ValidationException::withMessages([
                    'department_id' => ['Employees in other departments hold this designation.'],
                ]);
            }

            $changes = $designation->getDirty();
            $designation->save();

            if ($changes !== []) {
                $this->audit->record($creating ? 'designation.created' : 'designation.updated', $designation, new: $changes);
            }
        });

        return ApiResponse::success($this->presentDesignation($designation->load('department')), $message, $status);
    }

    private function allow(Request $request, PermissionName $permission): void
    {
        abort_unless($request->user()->can($permission->value), 403);
    }

    private function validated(Request $request, ?Department $department = null): array
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => mb_strtoupper(trim($request->input('code')))]);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('departments', 'name')->ignore($department)],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Rule::unique('departments', 'code')->ignore($department)],
            'description' => ['nullable', 'string', 'max:2000'],
            'parent_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'head_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
        ]);
    }

    private function reload(Department $department): array
    {
        $department->load(['parent', 'head'])->loadCount(['employees' => fn ($q) => $q
            ->whereIn('employment_status', EmploymentStatus::currentValues())]);

        return $this->present($department, true);
    }

    private function present(Department $d, bool $withCount): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'code' => $d->code,
            'description' => $d->description,
            'is_active' => $d->is_active,
            'parent' => $d->parent ? ['id' => $d->parent->id, 'name' => $d->parent->name] : null,
            'head' => $d->head ? ['id' => $d->head->id, 'full_name' => $d->head->full_name] : null,
            'employees_count' => $withCount ? (int) $d->employees_count : null,
        ];
    }

    private function presentDesignation(Designation $d): array
    {
        return [
            'id' => $d->id,
            'title' => $d->title,
            'description' => $d->description,
            'is_active' => $d->is_active,
            'department' => $d->department ? ['id' => $d->department->id, 'name' => $d->department->name] : null,
        ];
    }
}
