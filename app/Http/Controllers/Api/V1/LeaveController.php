<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LeaveStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeaveResource;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Services\AuditLogger;
use App\Services\Leave\ApproverResolver;
use App\Services\Leave\LeaveCalendar;
use App\Services\Leave\LeaveService;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveController extends Controller
{
    private const LIST_RELATIONS = ['employee.department', 'leaveType'];

    public function __construct(
        private readonly LeaveService $leave,
        private readonly ApproverResolver $approvers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['mine', 'approvals', 'all'])],
            'status' => ['nullable', Rule::enum(LeaveStatus::class)],
            'leave_type_id' => ['nullable', 'integer'],
            'employee_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(['start_date', '-start_date', 'submitted_at', '-submitted_at'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $view = $filters['view'] ?? 'mine';
        $query = LeaveApplication::query()->visibleTo($user)->with(self::LIST_RELATIONS);

        if ($view === 'mine') {
            $query->where('employee_id', $user->employee?->id ?? 0);
        } elseif ($view === 'approvals') {
            $query->whereKey($this->approvers->awaiting($request->user()));
        } else {
            // Other people's applications; drafts are never listed here.
            $query->where('status', '!=', LeaveStatus::Draft->value);
        }

        $query->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            // Narrows what the view already allows; it never widens it.
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $v) => $q->where('employee_id', $v))
            ->when($filters['leave_type_id'] ?? null, fn (Builder $q, $v) => $q->where('leave_type_id', $v))
            ->when($filters['from'] ?? null, fn (Builder $q, $v) => $q->whereDate('end_date', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, $v) => $q->whereDate('start_date', '<=', $v))
            ->when($filters['department_id'] ?? null, fn (Builder $q, $v) => $q
                ->whereHas('employee', fn (Builder $e) => $e->where('department_id', $v)));

        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->whereHas('employee', fn (Builder $e) => $e->where(fn (Builder $e) => $e
                ->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)
                ->orWhere('employee_number', 'like', $term)));
        }

        $sort = $filters['sort'] ?? '-start_date';
        $page = $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::paginated(LeaveResource::collection($page));
    }

    /** Counts for the navigation badge. */
    public function pendingCount(Request $request): JsonResponse
    {
        return ApiResponse::success(['approvals' => count($this->approvers->awaiting($request->user()))]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'starts_midday' => ['sometimes', 'boolean'],
            'ends_midday' => ['sometimes', 'boolean'],
            'employee_id' => ['nullable', 'integer'],
        ]);
        [$employee, $onBehalf] = $this->applicant($request, allowOthers: true);

        return ApiResponse::success($this->leave->preview(
            $employee, $data['leave_type_id'], $data['start_date'], $data['end_date'],
            $request->boolean('starts_midday'), $request->boolean('ends_midday'), waiveNotice: $onBehalf,
        ));
    }

    /** HR changes the dates of someone's pending or approved leave. */
    public function amend(Request $request, LeaveApplication $leave): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'starts_midday' => ['sometimes', 'boolean'],
            'ends_midday' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        abort_unless($request->user()->can(PermissionName::LeaveAmend->value)
            && ! $leave->isOwnedBy($request->user()), 403);

        $leave = $this->leave->amend($request->user(), $leave, [
            'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
            'starts_midday' => $request->boolean('starts_midday'), 'ends_midday' => $request->boolean('ends_midday'),
        ], $data['reason']);

        return $this->respond($request, $leave, 'Leave dates changed.');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, new LeaveApplication, 201);
    }

    public function update(Request $request, LeaveApplication $leave): JsonResponse
    {
        $this->ownDraft($request, $leave);

        return $this->save($request, $leave, 200);
    }

    public function submit(Request $request, LeaveApplication $leave): JsonResponse
    {
        abort_unless($leave->isOwnedBy($request->user()), 403);
        $leave = $this->leave->submit($request->user(), $leave);

        return $this->respond($request, $leave, 'Application submitted for approval.');
    }

    public function show(Request $request, LeaveApplication $leave): JsonResponse
    {
        return $this->respond($request, $leave);
    }

    public function destroy(Request $request, LeaveApplication $leave): JsonResponse
    {
        $this->ownDraft($request, $leave);
        $this->leave->deleteDraft($leave);

        return ApiResponse::success(message: 'Draft deleted.');
    }

    public function approve(Request $request, LeaveApplication $leave): JsonResponse
    {
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);
        $leave = $this->leave->approve($request->user(), $leave, $data['comment'] ?? null);

        return $this->respond($request, $leave, $leave->status === LeaveStatus::Approved
            ? 'Leave approved.' : 'Approved. Sent to the next approver.');
    }

    public function reject(Request $request, LeaveApplication $leave): JsonResponse
    {
        $data = $request->validate(['comment' => ['required', 'string', 'max:1000']]);

        return $this->respond($request, $this->leave->reject($request->user(), $leave, $data['comment']), 'Leave rejected.');
    }

    public function cancel(Request $request, LeaveApplication $leave): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($request, $this->leave->cancel($request->user(), $leave, $data['reason']), 'Leave cancelled.');
    }

    public function recall(Request $request, LeaveApplication $leave): JsonResponse
    {
        $data = $request->validate([
            'return_date' => ['required', 'date_format:Y-m-d'],
            'returns_midday' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        abort_unless($request->user()->canAny([
            PermissionName::LeaveApproveHr->value, PermissionName::LeaveOverride->value,
        ]) && ! $leave->isOwnedBy($request->user()), 403);

        $leave = $this->leave->recall($request->user(), $leave, $data['return_date'],
            $request->boolean('returns_midday'), $data['reason']);

        return $this->respond($request, $leave, 'Employee recalled from leave.');
    }

    public function attachment(Request $request, LeaveApplication $leave, AuditLogger $audit): StreamedResponse
    {
        abort_unless($this->mayOpenAttachment($request, $leave), 403);
        $disk = Storage::disk(config('hris.documents.disk'));
        abort_unless($leave->attachment_path && $disk->exists($leave->attachment_path), 404);
        $audit->record('leave.attachment_downloaded', $leave);

        return $disk->download($leave->attachment_path, $leave->attachment_name, [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    private function save(Request $request, LeaveApplication $application, int $status): JsonResponse
    {
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('is_active', true)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'starts_midday' => ['sometimes', 'boolean'],
            'ends_midday' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'submit' => ['sometimes', 'boolean'],
            'employee_id' => ['nullable', 'integer'],
            'attachment' => [
                'nullable',
                File::types(config('hris.documents.extensions'))->max(config('hris.documents.max_kilobytes')),
                'extensions:'.implode(',', config('hris.documents.extensions')),
            ],
        ]);

        $submit = $request->boolean('submit');
        // Someone else's leave can only be entered new, never by editing a draft.
        [$employee, $onBehalf] = $this->applicant($request, allowOthers: ! $application->exists);

        // Drafts are private to their owner, so leave entered for someone else is sent at once.
        if ($onBehalf && ! $submit) {
            throw ValidationException::withMessages([
                'application' => ['Leave entered for someone else is submitted straight away, not saved as a draft.'],
            ]);
        }

        $attributes = array_diff_key($data, array_flip(['submit', 'attachment', 'employee_id']));
        $attributes['starts_midday'] = $request->boolean('starts_midday');
        $attributes['ends_midday'] = $request->boolean('ends_midday');
        $user = $request->user();

        // Check the rules first, so a refused submission leaves nothing behind.
        if ($submit) {
            $this->ensureSubmittable($employee, $application, $attributes, $request->hasFile('attachment'), $onBehalf);
        }

        $application = $this->leave->saveDraft($user, $employee, $application, $attributes, $request->file('attachment'));

        if ($submit) {
            $application = $this->leave->submit($user, $application);
        }

        return $this->respond($request, $application,
            $submit ? 'Application submitted for approval.' : 'Draft saved.', $status);
    }

    private function ensureSubmittable(
        Employee $employee,
        LeaveApplication $existing,
        array $data,
        bool $hasFile,
        bool $onBehalf,
    ): void {
        $preview = $this->leave->preview($employee, (int) $data['leave_type_id'], $data['start_date'], $data['end_date'],
            $data['starts_midday'], $data['ends_midday'], waiveNotice: $onBehalf);
        $problems = $preview['problems'];

        if ($preview['requires_attachment'] && ! $hasFile && ! ($existing->exists && $existing->attachment_path)) {
            throw ValidationException::withMessages(['attachment' => ['A supporting document is required.']]);
        }

        if ($problems !== []) {
            throw ValidationException::withMessages(['application' => $problems]);
        }
    }

    /**
     * Whose leave this is: the caller's own, or the employee named in
     * employee_id when the caller may apply for others.
     *
     * @return array{0: Employee, 1: bool} the employee, and whether it is someone else
     */
    private function applicant(Request $request, bool $allowOthers = false): array
    {
        $user = $request->user();
        $own = $user->employee;
        $requested = $request->integer('employee_id') ?: null;

        if ($requested !== null && $requested !== $own?->id) {
            abort_unless($allowOthers && $user->can(PermissionName::LeaveApplyOnBehalf->value), 403);

            // Someone they may not see answers as missing.
            return [Employee::query()->leaveVisibleTo($user)->findOrFail($requested), true];
        }

        if (! $own) {
            throw ValidationException::withMessages([
                'application' => ['No employee record is linked to your account. Ask HR to link it.'],
            ]);
        }

        return [$own, false];
    }

    private function ownDraft(Request $request, LeaveApplication $leave): void
    {
        abort_unless($leave->isOwnedBy($request->user()), 403);
    }

    /** Supporting documents may be medical, so access is narrow. */
    private function mayOpenAttachment(Request $request, LeaveApplication $leave): bool
    {
        return $leave->isOwnedBy($request->user())
            || $request->user()->can(PermissionName::LeaveViewAttachments->value);
    }

    private function respond(Request $request, LeaveApplication $leave, string $message = 'OK', int $status = 200): JsonResponse
    {
        $leave = LeaveApplication::query()
            ->with([...self::LIST_RELATIONS, 'employee.manager', 'approvals.decider', 'policy', 'recaller',
                'enteredBy', 'amender'])
            ->findOrFail($leave->id);
        $user = $request->user();
        $own = $leave->isOwnedBy($user);
        $actingAs = $this->approvers->actingAs($leave, $user);
        $mayAmend = $this->leave->mayAmend($user, $leave);
        $calendar = app(LeaveCalendar::class);

        $balance = $own || $actingAs || $mayAmend ? LeaveBalance::query()->where([
            'employee_id' => $leave->employee_id,
            'leave_type_id' => $leave->leave_type_id,
            'leave_year' => $calendar->yearOf(CarbonImmutable::parse($leave->start_date->toDateString())),
        ])->first() : null;

        return ApiResponse::success([
            ...(new LeaveResource($leave))->toArray($request),
            'reason' => $leave->reason,
            'is_own' => $own,
            'attachment_name' => $leave->attachment_name,
            'decided_at' => $leave->decided_at?->toIso8601String(),
            'cancelled_at' => $leave->cancelled_at?->toIso8601String(),
            'cancel_reason' => $leave->cancel_reason,
            'current_step' => $leave->current_step,
            'allows_half_days' => (bool) $leave->policy?->allows_half_days,
            'applied_by' => $leave->applied_by ? $leave->enteredBy?->name : null,
            'amendment' => $leave->amended_at ? [
                'at' => $leave->amended_at->toIso8601String(),
                'by' => $leave->amender?->name,
                'reason' => $leave->amend_reason,
            ] : null,
            'recall' => $leave->recalled_at ? [
                'at' => $leave->recalled_at->toIso8601String(),
                'by' => $leave->recaller?->name,
                'reason' => $leave->recall_reason,
                'original_end_date' => $leave->original_end_date->format('Y-m-d'),
                'original_ends_midday' => $leave->original_ends_midday,
                'original_days' => $leave->original_days,
            ] : null,
            'approvals' => $leave->approvals->map(fn ($step) => [
                'sequence' => $step->sequence,
                'approver_type' => $step->approver_type->value,
                'label' => $step->approver_type->label(),
                'decision' => $step->decision,
                'decided_by' => $step->decider?->name,
                'acted_as' => $step->acted_as,
                'comment' => $step->comment,
                'decided_at' => $step->decided_at?->toIso8601String(),
            ])->values(),
            'waiting_for' => $leave->status->isOpen()
                ? $this->approvers->approvers($leave)->pluck('user.name')->values() : [],
            'balance' => $balance ? [
                'available' => $balance->is_limited ? $balance->available() : null,
                'pending' => $balance->pending,
                'used' => $balance->used,
            ] : null,
            'abilities' => [
                'edit' => $own && $leave->status === LeaveStatus::Draft,
                'decide' => $actingAs !== null,
                'acting_as' => $actingAs,
                'cancel' => $this->leave->mayCancel($user, $leave),
                'recall' => $this->leave->mayRecall($user, $leave),
                'amend' => $mayAmend,
                'open_attachment' => $leave->attachment_name !== null && $this->mayOpenAttachment($request, $leave),
            ],
        ], $message, $status);
    }
}
