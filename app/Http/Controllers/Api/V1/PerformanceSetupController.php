<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Enums\ReviewStage;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PerformanceCycle;
use App\Models\PerformanceRatingLevel;
use App\Models\PerformanceReview;
use App\Models\PerformanceTarget;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Performance\CycleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The rating scale, review cycles and departmental targets. */
class PerformanceSetupController extends Controller
{
    public function __construct(
        private readonly CycleService $cycles,
        private readonly AuditLogger $audit,
    ) {}

    public function scale(): JsonResponse
    {
        return ApiResponse::success(PerformanceRatingLevel::scale());
    }

    public function saveScale(Request $request): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $data = $request->validate([
            'levels' => ['required', 'array', 'min:2', 'max:10'],
            'levels.*.label' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'levels.*.description' => ['nullable', 'string', 'max:500'],
        ]);
        $this->cycles->saveScale($data['levels']);

        return ApiResponse::success(PerformanceRatingLevel::scale(),
            'Rating scale saved. It applies to cycles opened from now on.');
    }

    public function cycles(Request $request): JsonResponse
    {
        $user = $request->user();
        $visible = fn ($q) => $q->visibleTo($user);
        $cycles = PerformanceCycle::query()
            ->when(! $this->seesDrafts($user), fn ($q) => $q->where('status', '!=', 'draft'))
            ->withCount([
                'reviews' => $visible,
                'reviews as completed_count' => fn ($q) => $q->visibleTo($user)->where('stage', ReviewStage::Completed->value),
            ])
            ->orderByDesc('starts_on')->orderByDesc('id')->get();

        return ApiResponse::success($cycles->map(fn (PerformanceCycle $c) => [
            ...$this->summaryOf($c),
            'reviews' => $c->reviews_count,
            'completed' => $c->completed_count,
        ]));
    }

    public function showCycle(Request $request, PerformanceCycle $cycle): JsonResponse
    {
        abort_if($cycle->status === 'draft' && ! $this->seesDrafts($request->user()), 404);

        return $this->cycleDetail($request, $cycle);
    }

    public function storeCycle(Request $request): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $cycle = $this->cycles->save($request->user(), null, $this->validatedCycle($request));

        return $this->cycleDetail($request, $cycle, 'Cycle saved as a draft.', 201);
    }

    public function updateCycle(Request $request, PerformanceCycle $cycle): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $cycle = $this->cycles->save($request->user(), $cycle, $this->validatedCycle($request, $cycle));

        return $this->cycleDetail($request, $cycle, 'Cycle updated.');
    }

    public function destroyCycle(PerformanceCycle $cycle): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $this->cycles->delete($cycle);

        return ApiResponse::success(message: 'Draft cycle deleted.');
    }

    public function openCycle(Request $request, PerformanceCycle $cycle): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $data = $request->validate([
            'department_ids' => ['nullable', 'array'],
            'department_ids.*' => ['integer', Rule::exists('departments', 'id')],
        ]);
        $count = $this->cycles->open($request->user(), $cycle,
            array_map('intval', $data['department_ids'] ?? []));

        return $this->cycleDetail($request, $cycle->fresh(), "Cycle opened. Reviews started: {$count}.");
    }

    public function closeCycle(Request $request, PerformanceCycle $cycle): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $data = $request->validate(['cancel_unfinished' => ['nullable', 'boolean']]);
        $this->cycles->close($request->user(), $cycle, (bool) ($data['cancel_unfinished'] ?? false));

        return $this->cycleDetail($request, $cycle->fresh(), 'Cycle closed.');
    }

    public function addReview(Request $request, PerformanceCycle $cycle): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        $data = $request->validate(['employee_id' => ['required', 'integer', Rule::exists('employees', 'id')]]);
        $review = $this->cycles->addEmployee($request->user(), $cycle,
            Employee::withTrashed()->findOrFail($data['employee_id']));

        return ApiResponse::success(['id' => $review->id, 'reference' => $review->reference()], 'Review started.', 201);
    }

    public function targets(Request $request): JsonResponse
    {
        $filters = $request->validate(['cycle_id' => ['nullable', 'string', 'max:20']]);
        $user = $request->user();
        $managed = $this->managedDepartments($user);

        $targets = PerformanceTarget::query()->with('department', 'cycle')
            ->when(isset($filters['cycle_id']), fn ($q) => $q
                ->where('performance_cycle_id', PerformanceCycle::idFromReference($filters['cycle_id'])))
            ->when(! $this->seesDrafts($user), fn ($q) => $q
                ->whereHas('cycle', fn ($c) => $c->where('status', '!=', 'draft')))
            ->when(! PerformanceReview::seesEverything($user), fn ($q) => $q
                ->whereIn('department_id', [...$managed, ...$this->ownDepartments($user)]))
            ->orderBy('department_id')->orderBy('title')->get();

        return ApiResponse::success($targets->map(fn (PerformanceTarget $t) => [
            'id' => $t->id,
            'cycle_id' => $t->performance_cycle_id,
            'department' => ['id' => $t->department->id, 'name' => $t->department->name],
            'title' => $t->title,
            'description' => $t->description,
            'measure' => $t->measure,
            'can_edit' => $t->cycle->status !== 'closed' && in_array($t->department_id, $managed, true),
        ]));
    }

    public function storeTarget(Request $request, PerformanceCycle $cycle): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage, PermissionName::PerformanceAssess);
        $data = $this->validatedTarget($request);
        $this->ensureMayTarget($request->user(), $cycle, (int) $data['department_id']);

        $target = new PerformanceTarget($data);
        $target->forceFill(['performance_cycle_id' => $cycle->id, 'created_by' => $request->user()->id])->save();
        $this->audit->record('performance_target.saved', $target);

        return ApiResponse::success(['id' => $target->id], 'Target added.', 201);
    }

    public function updateTarget(Request $request, PerformanceTarget $target): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage, PermissionName::PerformanceAssess);
        $this->ensureMayTarget($request->user(), $target->cycle()->first(), $target->department_id);
        $data = $this->validatedTarget($request);
        $this->ensureMayTarget($request->user(), $target->cycle()->first(), (int) $data['department_id']);

        $target->fill($data)->save();
        $this->audit->record('performance_target.saved', $target);

        return ApiResponse::success(['id' => $target->id], 'Target updated.');
    }

    public function destroyTarget(Request $request, PerformanceTarget $target): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage, PermissionName::PerformanceAssess);
        $this->ensureMayTarget($request->user(), $target->cycle()->first(), $target->department_id);
        $this->audit->record('performance_target.deleted', $target);
        // Objectives that supported it stay, without the link.
        $target->delete();

        return ApiResponse::success(message: 'Target removed.');
    }

    private function seesDrafts(User $user): bool
    {
        return PerformanceReview::seesEverything($user) || $user->can(PermissionName::PerformanceAssess->value);
    }

    /** @return list<int> departments whose targets this user may set */
    private function managedDepartments(User $user): array
    {
        if ($user->can(PermissionName::PerformanceManage->value)) {
            return Department::query()->pluck('id')->all();
        }

        $own = $user->employee;

        if (! $own || ! $own->employment_status->isCurrent() || ! $user->can(PermissionName::PerformanceAssess->value)) {
            return [];
        }

        $headed = Department::where('head_employee_id', $own->id)->pluck('id')->all();

        return $headed === [] ? [] : Department::withDescendants($headed);
    }

    /** @return list<int> the user's own department and those above it */
    private function ownDepartments(User $user): array
    {
        $found = [];
        $id = $user->employee?->department_id;

        while ($id !== null && ! in_array($id, $found, true)) {
            $found[] = $id;
            $id = Department::find($id)?->parent_id;
        }

        return $found;
    }

    private function ensureMayTarget(User $user, PerformanceCycle $cycle, int $department): void
    {
        abort_unless(in_array($department, $this->managedDepartments($user), true), 403);
        abort_if($cycle->status === 'closed', 422, 'Targets of a closed cycle cannot be changed.');
    }

    private function validatedCycle(Request $request, ?PerformanceCycle $cycle = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('performance_cycles', 'name')->ignore($cycle?->id)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
    }

    private function validatedTarget(Request $request): array
    {
        return $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'measure' => ['nullable', 'string', 'max:300'],
        ]);
    }

    private function summaryOf(PerformanceCycle $c): array
    {
        return [
            'id' => $c->id, 'reference' => $c->reference(), 'name' => $c->name, 'status' => $c->status,
            'starts_on' => $c->starts_on->format('Y-m-d'), 'ends_on' => $c->ends_on->format('Y-m-d'),
            'due_on' => $c->due_on?->format('Y-m-d'),
        ];
    }

    private function cycleDetail(Request $request, PerformanceCycle $cycle, string $message = 'OK', int $status = 200): JsonResponse
    {
        $user = $request->user();
        $manage = $user->can(PermissionName::PerformanceManage->value);
        $counts = PerformanceReview::query()->visibleTo($user)->where('performance_cycle_id', $cycle->id)
            ->groupBy('stage')->selectRaw('stage, COUNT(*) as total')->toBase()->pluck('total', 'stage');
        $departments = $cycle->status === 'closed' ? [] : $this->managedDepartments($user);

        return ApiResponse::success([
            ...$this->summaryOf($cycle),
            'scale' => $cycle->scale,
            'reviews' => (int) $counts->sum(),
            'completed' => (int) ($counts[ReviewStage::Completed->value] ?? 0),
            'by_stage' => collect(ReviewStage::cases())
                ->map(fn (ReviewStage $s) => [
                    'stage' => $s->value, 'label' => $s->label(), 'total' => (int) ($counts[$s->value] ?? 0),
                ])
                ->filter(fn (array $row) => $row['total'] > 0)->values(),
            'target_departments' => Department::query()->whereIn('id', $departments)->orderBy('name')->get()
                ->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->name]),
            'abilities' => [
                'edit' => $manage && $cycle->status !== 'closed',
                'delete' => $manage && $cycle->status === 'draft',
                'open' => $manage && $cycle->status === 'draft',
                'close' => $manage && $cycle->status === 'open',
                'add_review' => $manage && $cycle->status === 'open',
                'add_target' => $departments !== [],
            ],
        ], $message, $status);
    }
}
