<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\PerformanceCycle;
use App\Enums\PermissionName;
use App\Enums\ReviewStage;
use App\Http\Controllers\Controller;
use App\Models\PerformanceObjective;
use App\Models\PerformanceReview;
use App\Models\User;
use App\Services\Performance\ReviewerResolver;
use App\Services\Performance\ReviewService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Routes bind reviews through visibleTo, so anything outside scope is not found. */
class PerformanceReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
        private readonly ReviewerResolver $reviewers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['mine', 'action', 'all'])],
            // A cycle reference, as in the page address, or its id.
            'cycle_id' => ['nullable', 'string', 'max:20'],
            'employee_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'stage' => ['nullable', Rule::enum(ReviewStage::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();
        $view = $filters['view'] ?? 'all';

        $query = PerformanceReview::query()->visibleTo($user)->with('cycle', 'employee.department')
            ->when($view === 'mine', fn (Builder $q) => $q->whereHas('employee', fn (Builder $e) => $e->where('user_id', $user->id)))
            ->when($view === 'action', fn (Builder $q) => $q->whereIn('id', $this->reviewers->awaiting($user)))
            ->when(isset($filters['cycle_id']), fn (Builder $q) => $q
                ->where('performance_cycle_id', PerformanceCycle::idFromReference($filters['cycle_id'])))
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $id) => $q->where('employee_id', $id))
            ->when($filters['department_id'] ?? null, fn (Builder $q, $id) => $q
                ->whereHas('employee', fn (Builder $e) => $e->where('department_id', $id)))
            ->when($filters['stage'] ?? null, fn (Builder $q, $stage) => $q->where('stage', $stage));

        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->whereHas('employee', fn (Builder $e) => $e->where(fn (Builder $e) => $e
                ->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)
                ->orWhere('employee_number', 'like', $term)));
        }

        $page = $query->orderByDesc('performance_cycle_id')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::page($page, fn (PerformanceReview $r) => $this->summaryOf($r, $user));
    }

    public function show(Request $request, PerformanceReview $review): JsonResponse
    {
        return $this->detail($request, $review);
    }

    public function objectives(Request $request, PerformanceReview $review): JsonResponse
    {
        $this->holder($request, $review);
        $data = $request->validate([
            'objectives' => ['present', 'array', 'max:20'],
            'objectives.*.id' => ['nullable', 'integer'],
            'objectives.*.kind' => ['required', Rule::in(PerformanceObjective::KINDS)],
            'objectives.*.title' => ['required', 'string', 'max:200'],
            'objectives.*.description' => ['nullable', 'string', 'max:1000'],
            'objectives.*.measure' => ['nullable', 'string', 'max:300'],
            'objectives.*.weight' => ['required', 'integer', 'between:1,100'],
            'objectives.*.performance_target_id' => ['nullable', 'integer'],
        ], [
            'objectives.*.title.required' => 'Give every objective a title.',
            'objectives.*.weight.required' => 'Give every objective a weight.',
            'objectives.*.weight.between' => 'Each weight is between 1 and 100.',
        ]);
        $this->reviews->saveObjectives($request->user(), $review, $data['objectives']);

        return $this->detail($request, $review, 'Objectives saved.');
    }

    public function release(Request $request, PerformanceReview $review): JsonResponse
    {
        $this->holder($request, $review);
        $this->reviews->release($request->user(), $review);

        return $this->detail($request, $review, 'Sent to the employee for self-assessment.');
    }

    public function assess(Request $request, PerformanceReview $review): JsonResponse
    {
        $this->holder($request, $review);
        $data = $request->validate([
            'stage' => ['required', Rule::in(['self', 'supervisor', 'head', 'hr'])],
            'submit' => ['required', 'boolean'],
            'summary' => ['nullable', 'string', 'max:4000'],
            'items' => ['nullable', 'array', 'max:20'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.rating' => ['nullable', 'integer'],
            'items.*.comment' => ['nullable', 'string', 'max:1000'],
            'items.*.result' => ['nullable', 'string', 'max:1000'],
        ]);
        $submit = (bool) $data['submit'];
        $this->reviews->assess($request->user(), $review, ReviewStage::from($data['stage']), $data, $submit);

        $message = match (true) {
            ! $submit => 'Saved. Nothing has been sent yet.',
            $data['stage'] === 'hr' => 'Review finalised.',
            default => 'Submitted.',
        };

        return $this->detail($request, $review, $message);
    }

    public function sendBack(Request $request, PerformanceReview $review): JsonResponse
    {
        abort_unless($this->reviews->maySendBack($review->load('cycle', 'employee'), $request->user()), 403);
        $this->reviews->sendBack($request->user(), $review, $this->reason($request));

        return $this->detail($request, $review, 'Sent back.');
    }

    public function skipSelf(Request $request, PerformanceReview $review): JsonResponse
    {
        abort_unless($this->reviews->mayManageSelfStage($review->load('cycle', 'employee'), $request->user()), 403);
        $this->reviews->skipSelf($request->user(), $review, $this->reason($request));

        return $this->detail($request, $review, 'Moved to the supervisor without a self-assessment.');
    }

    public function cancel(Request $request, PerformanceReview $review): JsonResponse
    {
        $this->permit(PermissionName::PerformanceManage);
        abort_if($review->load('employee')->isOwnedBy($request->user()), 403);
        $this->reviews->cancel($request->user(), $review, $this->reason($request));

        return $this->detail($request, $review, 'Review cancelled.');
    }

    /** Refuses before validation anyone who is not entitled to act on the current stage. */
    private function holder(Request $request, PerformanceReview $review): void
    {
        abort_unless($this->reviewers->actingAs($review->load('cycle', 'employee'), $request->user()) !== null, 403);
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
    }

    private function summaryOf(PerformanceReview $r, User $user): array
    {
        return [
            'id' => $r->id,
            'reference' => $r->reference(),
            'cycle' => [
                'id' => $r->cycle->id, 'reference' => $r->cycle->reference(), 'name' => $r->cycle->name, 'status' => $r->cycle->status,
                'due_on' => $r->cycle->due_on?->format('Y-m-d'),
            ],
            'employee' => [
                'id' => $r->employee->id, 'reference' => $r->employee->reference(), 'full_name' => $r->employee->full_name,
                'employee_number' => $r->employee->employee_number, 'department' => $r->employee->department->name,
            ],
            'stage' => $r->stage->value,
            'stage_label' => $r->stage->label(),
            'is_own' => $r->employee->isOwnedBy($user),
            // Set only on completion, so safe for the person concerned.
            'final_score' => $r->final_score,
            'final_rating' => $r->final_rating,
        ];
    }

    /**
     * What each reader may see. The person concerned sees their own words, and
     * everyone else's only once HR has finalised. Others see each part once it
     * has been submitted; unsent drafts stay with whoever is writing them.
     */
    private function detail(Request $request, PerformanceReview $review, string $message = 'OK'): JsonResponse
    {
        $r = PerformanceReview::with('cycle', 'employee.department', 'objectives.target', 'events.author',
            'selfSubmitter', 'supervisorSubmitter', 'headSubmitter', 'finaliser')->findOrFail($review->id);
        $user = $request->user();
        $own = $r->employee->isOwnedBy($user);
        $acting = $this->reviewers->actingAs($r, $user);
        $holds = fn (ReviewStage $s) => $r->stage === $s && $acting !== null;
        $done = $r->stage === ReviewStage::Completed;

        $showSelf = $own || $r->self_submitted_at !== null;
        $showSupervisor = $own ? $done : ($r->supervisor_submitted_at !== null || $holds(ReviewStage::Supervisor));
        $showHead = $own ? $done : ($r->head_submitted_at !== null || $holds(ReviewStage::Head));
        $showHr = $done || $holds(ReviewStage::Hr);
        $by = fn (?User $u, $at) => $at ? ['by' => $u?->name, 'at' => $at->toIso8601String()] : null;

        $data = [
            ...$this->summaryOf($r, $user),
            'cycle' => [
                'id' => $r->cycle->id, 'reference' => $r->cycle->reference(), 'name' => $r->cycle->name, 'status' => $r->cycle->status,
                'starts_on' => $r->cycle->starts_on->format('Y-m-d'), 'ends_on' => $r->cycle->ends_on->format('Y-m-d'),
                'due_on' => $r->cycle->due_on?->format('Y-m-d'),
            ],
            'scale' => $r->cycle->scale,
            'waiting_for' => $r->stage->isOpen() && $r->cycle->status === 'open'
                ? $this->reviewers->expected($r)->pluck('name')->values() : [],
            'return_reason' => $acting !== null ? $r->return_reason : null,
            'objectives' => $r->objectives->map(fn (PerformanceObjective $o) => [
                'id' => $o->id, 'kind' => $o->kind, 'title' => $o->title, 'description' => $o->description,
                'measure' => $o->measure, 'weight' => $o->weight,
                'performance_target_id' => $o->performance_target_id, 'target' => $o->target?->title,
                ...($showSelf ? [
                    'result' => $o->result, 'self_rating' => $o->self_rating, 'self_comment' => $o->self_comment,
                ] : []),
                ...($showSupervisor ? [
                    'supervisor_rating' => $o->supervisor_rating, 'supervisor_comment' => $o->supervisor_comment,
                ] : []),
            ])->values(),
            'self' => $showSelf ? [
                'summary' => $r->self_summary, 'score' => $r->self_score,
                'submitted' => $by($r->selfSubmitter, $r->self_submitted_at),
            ] : null,
            'supervisor' => $showSupervisor ? [
                'summary' => $r->supervisor_summary, 'score' => $r->supervisor_score,
                'submitted' => $by($r->supervisorSubmitter, $r->supervisor_submitted_at),
            ] : null,
            'head' => $showHead ? [
                'summary' => $r->head_comment, 'submitted' => $by($r->headSubmitter, $r->head_submitted_at),
            ] : null,
            'hr' => $showHr ? [
                'summary' => $r->hr_comment, 'submitted' => $by($r->finaliser, $r->finalised_at),
            ] : null,
            'target_options' => $holds(ReviewStage::Planning)
                ? $this->reviews->targetsFor($r)->map(fn ($t) => ['id' => $t->id, 'title' => $t->title])->values()
                : [],
            'acting_as' => $acting,
            'abilities' => [
                'plan' => $holds(ReviewStage::Planning),
                'assess' => $acting !== null && $r->stage !== ReviewStage::Planning ? $r->stage->value : null,
                'send_back' => $this->reviews->maySendBack($r, $user),
                'skip_self' => $this->reviews->mayManageSelfStage($r, $user),
                'cancel' => ! $own && $r->stage->isOpen() && $user->can(PermissionName::PerformanceManage->value),
            ],
            // The deliberations are not shown to the person concerned.
            'history' => $own ? null : $r->events->map(fn ($e) => [
                'id' => $e->id, 'event' => $e->event, 'comment' => $e->comment,
                'by' => $e->author?->name ?? 'System', 'at' => $e->created_at->toIso8601String(),
            ])->values(),
        ];

        return ApiResponse::success($data, $message);
    }
}
