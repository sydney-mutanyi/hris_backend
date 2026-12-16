<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Enums\LeaveStatus;
use App\Enums\ProbationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\SaveEmployeeRequest;
use App\Http\Resources\EmployeeListResource;
use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use App\Models\EmploymentHistory;
use App\Services\AuditLogger;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeLifecycle;
use App\Services\EmployeeService;
use App\Services\UserService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private const SORTS = ['last_name', 'employee_number', 'joined_on', 'employment_status'];

    private const LIST_RELATIONS = ['department', 'designation', 'manager'];

    public function __construct(private readonly EmployeeService $employees) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $sorts = [...self::SORTS, ...array_map(fn ($s) => "-{$s}", self::SORTS)];
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer'],
            'designation_id' => ['nullable', 'integer'],
            'employment_status' => ['nullable', Rule::enum(EmploymentStatus::class)],
            'employment_type' => ['nullable', Rule::enum(EmploymentType::class)],
            'archived' => ['nullable', Rule::in(['0', '1'])],
            'sort' => ['nullable', Rule::in($sorts)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $archived = ($filters['archived'] ?? '0') === '1';
        abort_if($archived && ! $request->user()->can(PermissionName::EmployeesManage->value), 403);

        $sort = $filters['sort'] ?? 'last_name';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        $query = Employee::query()
            ->when($archived, fn (Builder $q) => $q->onlyTrashed())
            ->visibleTo($request->user())
            ->with(self::LIST_RELATIONS);

        foreach (['department_id', 'designation_id', 'employment_status', 'employment_type'] as $column) {
            $query->when($filters[$column] ?? null, fn (Builder $q, $value) => $q->where($column, $value));
        }

        // Every word must match a name or the employee number.
        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('first_name', 'like', $term)
                ->orWhere('middle_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('employee_number', 'like', $term));
        }

        $page = $query->orderBy(ltrim($sort, '-'), $direction)->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::paginated(EmployeeListResource::collection($page));
    }

    /** Fixed choices used by forms and filters. */
    public function lookups(): JsonResponse
    {
        $list = fn (array $cases) => array_map(fn ($c) => ['value' => $c->value, 'label' => $c->label()], $cases);

        return ApiResponse::success([
            'employment_statuses' => array_map(
                fn (EmploymentStatus $s) => ['value' => $s->value, 'label' => $s->label(), 'is_current' => $s->isCurrent()],
                EmploymentStatus::cases(),
            ),
            'employment_types' => $list(EmploymentType::cases()),
            'probation_statuses' => $list(ProbationStatus::cases()),
        ]);
    }

    /** Current employees for choosing a manager or department head. */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();
        $everyone = $user->canAny([PermissionName::EmployeesManage->value, PermissionName::DepartmentsManage->value]);
        // Applying for others and opening cases need a list too, limited to people they may see.
        $forLeave = $user->can(PermissionName::LeaveApplyOnBehalf->value);
        abort_unless($everyone || $forLeave || $user->can(PermissionName::CasesManage->value), 403);

        $options = Employee::query()
            ->when(! $everyone, fn ($q) => $forLeave ? $q->leaveVisibleTo($user) : $q->visibleTo($user))
            ->whereIn('employment_status', EmploymentStatus::currentValues())
            ->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'employee_number', 'first_name', 'middle_name', 'last_name'])
            ->map(fn (Employee $e) => [
                'id' => $e->id, 'full_name' => $e->full_name, 'employee_number' => $e->employee_number,
            ]);

        return ApiResponse::success($options);
    }

    /** The signed-in person's own record, or null when none is linked. */
    public function mine(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;

        return ApiResponse::success($employee ? EmployeeResource::make($employee) : null);
    }

    public function show(Employee $employee): JsonResponse
    {
        return $this->respond($employee);
    }

    public function store(SaveEmployeeRequest $request): JsonResponse
    {
        $employee = $this->employees->create(
            $request->user(),
            $request->employeeData(),
            $request->validated('account_email'),
            $request->validated('account_access') === 'temporary',
            linkOwnAccount: (bool) $request->validated('link_own_account'),
            // On unless HR turns it off: a new starter sees their checklist from the first sign-in.
            startOnboarding: (bool) ($request->validated('start_onboarding') ?? true),
        );

        return $this->respond($employee, $employee->user_id === $request->user()->id
            ? 'Your staff record is created and linked to your account. You can now apply for leave.'
            : 'Employee record and sign-in account created.', 201, $employee->issuedCredentials);
    }

    public function update(SaveEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $employee = $this->employees->update(
            $request->user(),
            $employee,
            $request->employeeData(),
            $request->validated('effective_on') ?? now(config('app.org_timezone'))->toDateString(),
            $request->validated('reason'),
        );

        return $this->respond($employee, 'Employee record updated.');
    }

    /** What a change of reporting manager touches, shown before it is made. */
    public function managerImpact(Employee $employee): JsonResponse
    {
        $this->authorize('changeManager', $employee);

        return ApiResponse::success([
            'open_leave' => $employee->leaveApplications()->whereIn('status', LeaveStatus::openValues())->count(),
            'direct_reports' => $employee->directReports()
                ->whereIn('employment_status', EmploymentStatus::currentValues())->count(),
        ]);
    }

    public function changeManager(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('changeManager', $employee);
        $data = $request->validate([
            'manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
            'effective_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $employee = $this->employees->changeManager(
            $request->user(), $employee, $data['manager_id'] ?? null, $data['effective_on'], $data['reason'],
        );

        return $this->respond($employee, 'Reporting manager changed.');
    }

    public function changeStatus(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('changeStatus', $employee);
        $data = $request->validate([
            'employment_status' => ['required', Rule::enum(EmploymentStatus::class)],
            'effective_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'],
            'deactivate_account' => ['sometimes', 'boolean'],
        ]);

        $employee = $this->employees->changeStatus(
            $request->user(),
            $employee,
            EmploymentStatus::from($data['employment_status']),
            $data['effective_on'],
            $data['reason'],
            $request->boolean('deactivate_account'),
        );

        return $this->respond($employee, 'Employment status updated.');
    }

    public function destroy(Employee $employee): JsonResponse
    {
        $this->authorize('archive', $employee);
        $this->employees->archive($employee);

        return ApiResponse::success(message: 'Employee record archived.');
    }

    public function restore(Employee $employee): JsonResponse
    {
        $this->authorize('archive', $employee);

        return $this->respond($this->employees->restore($employee), 'Employee record restored.');
    }

    public function history(Employee $employee): JsonResponse
    {
        $this->authorize('viewHistory', $employee);

        $entries = $employee->histories()->with('author')
            ->orderByDesc('effective_on')->orderByDesc('id')->get()
            ->map(fn (EmploymentHistory $h) => [
                'id' => $h->id,
                'change_type' => $h->change_type,
                'changes' => $h->getAttribute('changes'),
                'effective_on' => $h->effective_on->format('Y-m-d'),
                'reason' => $h->reason,
                'changed_by' => $h->author?->name,
                'created_at' => $h->created_at->toIso8601String(),
            ]);

        return ApiResponse::success($entries);
    }

    /** Replaces both contact lists. */
    public function updateContacts(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('updateSensitive', $employee);
        $data = $request->validate(EmployeeService::contactRules('present'));
        $this->employees->replaceContacts($employee, $data['emergency_contacts'], $data['next_of_kin']);

        return $this->respond($employee, 'Contacts saved.');
    }

    /** Account, record and checklist progress of one person. */
    public function lifecycle(Request $request, Employee $employee, EmployeeLifecycle $lifecycle): JsonResponse
    {
        abort_unless($employee->isOwnedBy($request->user())
            || $request->user()->can(PermissionName::OnboardingView->value)
            || $request->user()->can('manageAccount', $employee), 403);

        return ApiResponse::success($lifecycle->summary($request->user(), $employee));
    }

    /** Sends the invitation again to the account linked to this record. */
    public function invite(Request $request, Employee $employee, UserService $users): JsonResponse
    {
        $this->authorize('manageAccount', $employee);
        $account = $employee->user;

        if ($account === null) {
            throw ValidationException::withMessages(['user' => ['This employee has no account to invite.']]);
        }

        abort_unless($request->user()->canManage($account), 403);
        $users->invite($account);

        return $this->respond($employee, 'The invitation email has been queued.');
    }

    /** Creates the account, or links the existing one that uses this email. */
    public function linkAccount(Request $request, Employee $employee, EmployeeAccountService $accounts): JsonResponse
    {
        $this->authorize('manageAccount', $employee);
        $this->normaliseEmail($request);
        $data = $request->validate([
            'account_email' => ['nullable', 'email', 'max:255'],
            'account_access' => ['sometimes', 'nullable', Rule::in(['invitation', 'temporary'])],
        ]);

        $result = $accounts->provision(
            $request->user(),
            $employee,
            $data['account_email'] ?? null,
            ($data['account_access'] ?? null) === 'temporary',
        );

        $message = match (true) {
            ! $result['created'] => 'Existing account linked.',
            $result['credentials'] !== null => 'Account created.',
            default => 'Account created. The invitation email has been queued.',
        };

        return $this->respond($employee, $message, credentials: $result['credentials']);
    }

    public function unlinkAccount(Request $request, Employee $employee, EmployeeAccountService $accounts): JsonResponse
    {
        $this->authorize('manageAccount', $employee);
        $accounts->detach($request->user(), $employee);

        return $this->respond($employee, 'Account unlinked. It has not been deactivated.');
    }

    public function changeAccountEmail(Request $request, Employee $employee, EmployeeAccountService $accounts): JsonResponse
    {
        $this->authorize('manageAccount', $employee);
        $this->normaliseEmail($request);
        $data = $request->validate(['account_email' => ['required', 'email', 'max:255']]);
        $accounts->changeEmail($request->user(), $employee, $data['account_email']);

        return $this->respond($employee, 'Sign-in email saved.');
    }

    public function changeAccountStatus(Request $request, Employee $employee, EmployeeAccountService $accounts): JsonResponse
    {
        $this->authorize('manageAccount', $employee);
        $request->validate(['is_active' => ['required', 'boolean']]);
        $accounts->setActive($request->user(), $employee, $request->boolean('is_active'));

        return $this->respond($employee, $request->boolean('is_active') ? 'Account activated.' : 'Account deactivated.');
    }

    public function resetAccountPassword(Request $request, Employee $employee, EmployeeAccountService $accounts): JsonResponse
    {
        $this->authorize('manageAccount', $employee);
        $data = $request->validate(['method' => ['required', Rule::in(['link', 'temporary'])]]);

        if ($data['method'] === 'link') {
            $accounts->sendPasswordLink($employee);

            return $this->respond($employee, 'The password email has been queued.');
        }

        $credentials = $accounts->issueTemporaryPassword($request->user(), $employee);

        return $this->respond($employee, 'Temporary password issued.', credentials: $credentials);
    }

    private function normaliseEmail(Request $request): void
    {
        if (is_string($request->input('account_email'))) {
            $request->merge(['account_email' => mb_strtolower(trim($request->input('account_email')))]);
        }
    }

    private function respond(Employee $employee, string $message = 'OK', int $status = 200, ?array $credentials = null): JsonResponse
    {
        $employee = Employee::withTrashed()
            ->with([...self::LIST_RELATIONS, 'user', 'emergencyContacts', 'nextOfKin'])
            ->findOrFail($employee->id);
        $employee->issuedCredentials = $credentials;

        return ApiResponse::success(EmployeeResource::make($employee), $message, $status);
    }
}
