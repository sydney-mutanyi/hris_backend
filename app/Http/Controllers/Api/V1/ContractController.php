<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractWording;
use App\Models\Employee;
use App\Services\ContractService;
use App\Services\ExpiryService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContractController extends Controller
{
    public function __construct(
        private readonly ContractService $contracts,
        private readonly ExpiryService $expiry,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'state' => ['nullable', Rule::in(Contract::STATES)],
            'employee_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Contract::query()->visibleTo($request->user())->with('employee.department', 'renewal')
            ->when($filters['state'] ?? null, fn (Builder $q, $state) => $q->inState($state, $this->contracts->today(), $this->window()))
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $id) => $q->where('employee_id', $id))
            ->when($filters['department_id'] ?? null, fn (Builder $q, $id) => $q
                ->whereHas('employee', fn (Builder $e) => $e->where('department_id', $id)));

        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->whereHas('employee', fn (Builder $e) => $e->where(fn (Builder $e) => $e
                ->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)
                ->orWhere('employee_number', 'like', $term)));
        }

        // Soonest end first; open-ended contracts last.
        $page = $query->orderByRaw('end_date IS NULL')->orderBy('end_date')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::page($page, fn (Contract $c) => $this->summaryOf($c));
    }

    public function summary(Request $request): JsonResponse
    {
        $this->permit(PermissionName::ContractsView, PermissionName::ContractsRecommend);

        $count = fn (string $state) => Contract::query()->visibleTo($request->user())
            ->inState($state, $this->contracts->today(), $this->window());

        return ApiResponse::success([
            'window_days' => $this->window(),
            'expiring' => $count('expiring')->count(),
            'overdue' => $count('overdue')->count(),
            // Ending soon or overdue with nothing decided.
            'awaiting_decision' => Contract::query()->visibleTo($request->user())->where('status', 'active')
                ->whereNull('decision')
                ->whereDate('end_date', '<=', $this->contracts->today()->addDays($this->window())->toDateString())
                ->count(),
            'drafts' => $request->user()->can(PermissionName::ContractsView->value) ? $count('draft')->count() : null,
        ]);
    }

    public function show(Request $request, Contract $contract): JsonResponse
    {
        return $this->detail($request, $contract);
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        $this->permit(PermissionName::ContractsManage);
        $this->ensureNotOwn($request, $employee);
        $contract = $this->contracts->createDraft($request->user(), $employee, $this->validated($request));

        return $this->detail($request, $contract, 'Draft contract saved.', 201);
    }

    public function update(Request $request, Contract $contract): JsonResponse
    {
        $this->managed($request, $contract);
        $draft = $contract->status === 'draft';
        $contract = $this->contracts->update($request->user(), $contract, $this->validated($request, $draft));

        return $this->detail($request, $contract, 'Contract updated.');
    }

    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        $this->managed($request, $contract);
        $kept = $this->contracts->delete($request->user(), $contract);

        return ApiResponse::success(message: $kept
            ? 'Draft cancelled. What was issued is kept on record.' : 'Draft deleted.');
    }

    public function activate(Request $request, Contract $contract): JsonResponse
    {
        $this->managed($request, $contract);
        $contract = $this->contracts->activate($request->user(), $contract);

        return $this->detail($request, $contract, $contract->status === 'upcoming'
            ? 'Contract scheduled. It takes effect on its start date.' : 'Contract is now in force.');
    }

    public function recommend(Request $request, Contract $contract): JsonResponse
    {
        abort_unless($this->mayRecommend($request, $contract), 403);
        $data = $this->choice($request);
        $contract = $this->contracts->recommend($request->user(), $contract, $data['choice'], $data['comment'] ?? null);

        return $this->detail($request, $contract, 'Recommendation sent to HR.');
    }

    public function decide(Request $request, Contract $contract): JsonResponse
    {
        $this->managed($request, $contract);
        $data = $this->choice($request);
        $contract = $this->contracts->decide($request->user(), $contract, $data['choice'], $data['comment'] ?? null);

        return $this->detail($request, $contract, $data['choice'] === 'renew'
            ? 'Renewal drafted. Check its terms, then activate it.' : 'Decision recorded. Employment is unchanged.');
    }

    public function end(Request $request, Contract $contract): JsonResponse
    {
        $this->managed($request, $contract);
        $data = $request->validate([
            'ended_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->contracts->today()->toDateString()],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $contract = $this->contracts->end($request->user(), $contract, $data['ended_on'], $data['reason']);

        return $this->detail($request, $contract, 'Contract ended. Change the employment status separately if needed.');
    }

    private function window(): int
    {
        return max($this->expiry->warningDays());
    }

    private function validated(Request $request, bool $draft = true): array
    {
        $paperwork = [
            'notice_period_days' => ['nullable', 'integer', 'between:0,730'],
            'employee_document_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];

        return $request->validate($draft ? [
            'contract_type' => ['required', Rule::enum(EmploymentType::class)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            ...$paperwork,
        ] : $paperwork);
    }

    private function choice(Request $request): array
    {
        return $request->validate([
            'choice' => ['required', Rule::in(Contract::CHOICES)],
            // A refusal needs a reason on record.
            'comment' => ['nullable', 'required_if:choice,do_not_renew', 'string', 'max:1000'],
        ], [
            'comment.required_if' => 'Give a reason for not renewing.',
        ]);
    }

    /** Nobody prepares, approves or ends their own contract without contracts.override. */
    private function ensureNotOwn(Request $request, Employee $employee): void
    {
        abort_if(Contract::boundAsSubject($employee, $request->user()), 403);
    }

    private function managed(Request $request, Contract $contract): void
    {
        $this->permit(PermissionName::ContractsManage);
        $this->ensureNotOwn($request, $contract->employee);
    }

    private function mayRecommend(Request $request, Contract $contract): bool
    {
        $user = $request->user();

        return $contract->status === 'active' && $contract->end_date !== null
            && ! $contract->employee->isOwnedBy($user)
            && collect($this->contracts->heads($contract->employee))->contains('id', $user->id);
    }

    private function summaryOf(Contract $c): array
    {
        return [
            'id' => $c->id,
            'reference' => $c->reference(),
            'employee' => [
                'id' => $c->employee->id, 'reference' => $c->employee->reference(), 'full_name' => $c->employee->full_name,
                'employee_number' => $c->employee->employee_number, 'department' => $c->employee->department->name,
            ],
            'contract_type' => $c->contract_type,
            'start_date' => $c->start_date->format('Y-m-d'),
            'end_date' => $c->end_date?->format('Y-m-d'),
            'status' => $c->status,
            'state' => $c->state($this->contracts->today(), $this->window()),
            // Deliberations are not shown to the person concerned.
            'decision' => $c->employee->user_id === request()->user()->id ? null : $c->decision,
        ];
    }

    private function detail(Request $request, Contract $contract, string $message = 'OK', int $status = 200): JsonResponse
    {
        $c = Contract::with('employee.department', 'employee.user', 'document.category', 'renewal', 'events.author',
            'recommender', 'decider', 'wording')->findOrFail($contract->id);
        $user = $request->user();
        $own = Contract::boundAsSubject($c->employee, $user);
        $manage = ! $own && $user->can(PermissionName::ContractsManage->value);
        // The person concerned sees the terms, not the deliberations about them.
        $internal = ! $own && $user->canAny([
            PermissionName::ContractsView->value, PermissionName::ContractsRecommend->value,
        ]);
        $document = $c->document;
        $maySeeDocument = $document && ! $document->trashed() && ($own
            ? $document->category->visible_to_employee
            : $user->can(PermissionName::DocumentsView->value));
        $decidable = $c->status === 'active' && $c->end_date !== null;
        $copies = $c->issuedCopies()->exists();
        // Absent for anyone who may not open the wording.
        $wording = $own
            ? ($c->wording?->isIssued() ? ['status' => 'issued'] : null)
            : (ContractWording::staffMayRead($user)
                && ($c->wording || $copies || ($manage && $c->status === 'draft'))
                    ? ['status' => $c->wording?->status] : null);

        $data = [
            ...$this->summaryOf($c),
            'notice_period_days' => $c->notice_period_days,
            'notice_due_on' => $c->end_date && $c->notice_period_days !== null
                ? $c->end_date->copy()->subDays($c->notice_period_days)->format('Y-m-d') : null,
            'ended_on' => $c->ended_on?->format('Y-m-d'),
            'document' => $maySeeDocument ? ['id' => $document->id, 'title' => $document->title,
                'original_name' => $document->original_name] : null,
            'has_document' => $document !== null,
            'wording' => $wording,
            'previous_id' => $c->previous_contract_id,
            'previous_reference' => Contract::referenceFor($c->previous_contract_id),
            'renewal_id' => $manage || ($c->renewal && $c->renewal->status !== 'draft') ? $c->renewal?->id : null,
            'renewal_reference' => $manage || ($c->renewal && $c->renewal->status !== 'draft') ? $c->renewal?->reference() : null,
            'abilities' => [
                'edit' => $manage && ! in_array($c->status, ['renewed', 'ended', 'cancelled'], true),
                'delete' => $manage && $c->status === 'draft',
                // Deleting then means cancelling.
                'keeps_copy' => $manage && $c->status === 'draft' && $copies,
                'activate' => $manage && $c->status === 'draft',
                'recommend' => $this->mayRecommend($request, $c) && $c->decision === null,
                'decide' => $manage && $decidable && ($c->renewal === null || $c->renewal->status === 'draft'),
                'end' => $manage && in_array($c->status, ['active', 'upcoming'], true),
            ],
        ];

        if ($internal) {
            $data += [
                'notes' => $c->notes,
                'end_reason' => $c->end_reason,
                'recommendation' => $c->recommendation ? [
                    'choice' => $c->recommendation, 'comment' => $c->recommendation_comment,
                    'by' => $c->recommender?->name, 'at' => $c->recommended_at?->toIso8601String(),
                ] : null,
                'decision_record' => $c->decision ? [
                    'choice' => $c->decision, 'comment' => $c->decision_comment,
                    'by' => $c->decider?->name, 'at' => $c->decided_at?->toIso8601String(),
                ] : null,
                'history' => $c->events->map(fn ($e) => [
                    'id' => $e->id, 'event' => $e->event, 'comment' => $e->comment,
                    'by' => $e->author?->name ?? 'System', 'at' => $e->created_at->toIso8601String(),
                ])->values(),
            ];
        }

        return ApiResponse::success($data, $message, $status);
    }
}
