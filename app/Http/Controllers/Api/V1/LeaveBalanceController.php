<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\LeaveEntry;
use App\Enums\LeaveStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeaveTransaction;
use App\Models\LeaveType;
use App\Services\AuditLogger;
use App\Services\Leave\BalanceService;
use App\Services\Leave\LeaveCalendar;
use App\Services\Leave\LeaveLedger;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Balances, their history and leave reports. */
class LeaveBalanceController extends Controller
{
    public function __construct(
        private readonly BalanceService $balances,
        private readonly LeaveCalendar $calendar,
    ) {}

    /** One employee's balances: the caller's own unless another is named. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
        ]);

        $employee = isset($data['employee_id'])
            ? Employee::query()->leaveVisibleTo($request->user())->findOrFail($data['employee_id'])
            : $request->user()->employee;
        $current = $this->calendar->yearOf($this->calendar->today());
        $year = (int) ($data['year'] ?? $current);

        if (! $employee) {
            return ApiResponse::success(['year' => $year, 'employee' => null, 'balances' => []]);
        }

        // Only the current and next year are worked out; older years are read as recorded.
        $list = $year === $current || $year === $current + 1
            ? $this->balances->syncAll($employee, $year)
            : LeaveBalance::with('leaveType')->where(['employee_id' => $employee->id, 'leave_year' => $year])->get()->all();

        return ApiResponse::success([
            'year' => $year,
            'employee' => ['id' => $employee->id, 'full_name' => $employee->full_name],
            'balances' => array_map(fn (LeaveBalance $b) => $this->present($b), $list),
        ]);
    }

    public function transactions(Request $request, LeaveBalance $balance): JsonResponse
    {
        abort_unless(Employee::withTrashed()->leaveVisibleTo($request->user())->whereKey($balance->employee_id)->exists(), 404);

        $entries = $balance->transactions()->with('author')->orderByDesc('id')->get()
            ->map(fn (LeaveTransaction $t) => [
                'id' => $t->id,
                'type' => $t->type->value,
                'column' => $t->type->column(),
                'days' => $t->days,
                'reason' => $t->reason,
                'application_id' => $t->leave_application_id,
                'created_by' => $t->author?->name ?? 'System',
                'created_at' => $t->created_at->toIso8601String(),
            ]);

        return ApiResponse::success($entries);
    }

    public function adjust(Request $request, LeaveLedger $ledger, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can(PermissionName::LeaveAdjustBalances->value), 403);

        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'days' => ['required', 'numeric', 'between:-366,366', 'not_in:0'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $employee = Employee::findOrFail($data['employee_id']);
        // Nobody changes their own balance.
        abort_if($employee->isOwnedBy($user), 403);

        $balance = DB::transaction(function () use ($data, $employee, $user, $ledger, $audit) {
            $balance = $this->balances->sync($employee, $data['leave_type_id'], $data['year']);

            if (! $balance || ! $balance->is_limited) {
                throw ValidationException::withMessages([
                    'leave_type_id' => ['This employee has no limited balance of that type for the year.'],
                ]);
            }

            if (round($balance->available() + $data['days'], 2) < 0) {
                throw ValidationException::withMessages(['days' => ['The balance cannot go below zero.']]);
            }

            $ledger->post($balance, LeaveEntry::Adjustment, (float) $data['days'], $data['reason'], $user->id);
            $audit->record('leave.balance_adjusted', $balance, new: ['days' => $data['days'], 'reason' => $data['reason']]);

            return $balance;
        });

        return ApiResponse::success($this->present($balance->load('leaveType')), 'Balance adjusted.');
    }

    /** Balances across the people the caller may see. */
    public function report(Request $request): JsonResponse
    {
        $this->allowReports($request);
        $filters = $this->reportFilters($request);
        $year = (int) ($filters['year'] ?? $this->calendar->yearOf($this->calendar->today()));

        $page = $this->reportQuery($request, $filters, $year)
            ->with(['employee.department', 'leaveType'])
            ->join('employees', 'employees.id', '=', 'leave_balances.employee_id')
            ->orderBy('employees.last_name')->orderBy('employees.first_name')->orderBy('leave_balances.id')
            ->select('leave_balances.*')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => collect($page->items())->map(fn (LeaveBalance $b) => [
                ...$this->present($b),
                'employee' => [
                    'id' => $b->employee->id,
                    'full_name' => $b->employee->full_name,
                    'employee_number' => $b->employee->employee_number,
                    'department' => $b->employee->department->name,
                    'is_self' => $b->employee->isOwnedBy($request->user()),
                ],
            ]),
            'meta' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /** Utilisation by leave type, application counts and upcoming absences. */
    public function summary(Request $request): JsonResponse
    {
        $this->allowReports($request);
        $filters = $this->reportFilters($request);
        $year = (int) ($filters['year'] ?? $this->calendar->yearOf($this->calendar->today()));
        $types = LeaveType::pluck('name', 'id');

        $utilisation = $this->reportQuery($request, $filters, $year)
            ->groupBy('leave_type_id')
            ->selectRaw('leave_type_id, COUNT(*) as employees, SUM(entitled + carried_over + adjusted) as allocated, SUM(used) as used, SUM(pending) as pending')
            ->toBase()->get()
            ->map(fn ($row) => [
                'leave_type' => $types[$row->leave_type_id],
                'employees' => (int) $row->employees,
                'allocated' => (float) $row->allocated,
                'used' => (float) $row->used,
                'pending' => (float) $row->pending,
            ])->sortBy('leave_type')->values();

        $applications = fn () => LeaveApplication::query()
            ->visibleTo($request->user())
            ->where('status', '!=', LeaveStatus::Draft->value)
            ->when($filters['department_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('employee', fn ($e) => $e->where('department_id', $id)));

        $counts = $applications()
            ->whereDate('start_date', '>=', $this->calendar->yearStart($year)->toDateString())
            ->whereDate('start_date', '<=', $this->calendar->yearEnd($year)->toDateString())
            ->groupBy('status')->selectRaw('status, COUNT(*) as total')->toBase()->pluck('total', 'status');

        $today = $this->calendar->today();
        $upcoming = $applications()
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('end_date', '>=', $today->toDateString())
            ->whereDate('start_date', '<=', $today->addDays(30)->toDateString())
            ->with(['employee.department', 'leaveType'])
            ->orderBy('start_date')->limit(50)->get()
            ->map(fn (LeaveApplication $a) => [
                'id' => $a->id,
                'reference' => $a->reference(),
                'employee' => $a->employee->full_name,
                'department' => $a->employee->department->name,
                'leave_type' => $a->leaveType->name,
                'start_date' => $a->start_date->format('Y-m-d'),
                'end_date' => $a->end_date->format('Y-m-d'),
                'starts_midday' => $a->starts_midday,
                'ends_midday' => $a->ends_midday,
            ]);

        return ApiResponse::success([
            'year' => $year,
            'utilisation' => $utilisation,
            'applications' => array_map(fn (LeaveStatus $s) => [
                'status' => $s->value, 'label' => $s->label(), 'total' => (int) ($counts[$s->value] ?? 0),
            ], array_values(array_filter(LeaveStatus::cases(), fn ($s) => $s !== LeaveStatus::Draft))),
            'upcoming' => $upcoming,
        ]);
    }

    private function allowReports(Request $request): void
    {
        abort_unless($request->user()->canAny([
            PermissionName::LeaveViewAll->value, PermissionName::LeaveApproveAssigned->value,
        ]), 403);
    }

    private function reportFilters(Request $request): array
    {
        return $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'department_id' => ['nullable', 'integer'],
            'leave_type_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function reportQuery(Request $request, array $filters, int $year): Builder
    {
        return LeaveBalance::query()
            ->where('leave_year', $year)
            ->when($filters['leave_type_id'] ?? null, fn ($q, $id) => $q->where('leave_type_id', $id))
            ->whereHas('employee', fn (Builder $e) => $e
                ->leaveVisibleTo($request->user())
                ->whereIn('employment_status', EmploymentStatus::currentValues())
                ->when($filters['department_id'] ?? null, fn ($q, $id) => $q->where('department_id', $id)));
    }

    private function present(LeaveBalance $b): array
    {
        return [
            'id' => $b->id,
            'leave_type' => ['id' => $b->leave_type_id, 'name' => $b->leaveType->name],
            'year' => $b->leave_year,
            'is_limited' => $b->is_limited,
            'entitled' => $b->entitled,
            'carried_over' => $b->carried_over,
            'adjusted' => $b->adjusted,
            'used' => $b->used,
            'pending' => $b->pending,
            'available' => $b->is_limited ? $b->available() : null,
        ];
    }
}
