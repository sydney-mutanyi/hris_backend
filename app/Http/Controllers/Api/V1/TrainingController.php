<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\TrainingRecord;
use App\Services\AuditLogger;
use App\Services\ExpiryService;
use App\Services\TrainingService;
use App\Support\ApiResponse;
use App\Support\PrivateFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Courses, certificates and licences, with their expiry dates. */
class TrainingController extends Controller
{
    public function __construct(private readonly TrainingService $training) {}

    public function index(Request $request, ExpiryService $expiry): JsonResponse
    {
        $filters = $request->validate([
            'employee_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(TrainingRecord::STATUSES)],
            'kind' => ['nullable', Rule::in(TrainingRecord::KINDS)],
            // Verified records expiring within this many days; 0 means already expired.
            'expiring_within' => ['nullable', 'integer', 'between:0,366'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = $expiry->today()->toDateString();

        $query = TrainingRecord::query()->visibleTo($request->user())->with('employee.department')
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $v) => $q->where('employee_id', $v))
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->when($filters['kind'] ?? null, fn (Builder $q, $v) => $q->where('kind', $v));

        if (isset($filters['expiring_within'])) {
            $days = (int) $filters['expiring_within'];
            $query->where('status', 'verified')->whereNotNull('expires_on')
                ->whereHas('employee', fn (Builder $e) => $e->whereIn('employment_status', EmploymentStatus::currentValues()))
                ->when($days === 0,
                    fn (Builder $q) => $q->whereDate('expires_on', '<', $today),
                    fn (Builder $q) => $q->whereDate('expires_on', '>=', $today)
                        ->whereDate('expires_on', '<=', $expiry->today()->addDays($days)->toDateString()));
        }

        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('title', 'like', $term)->orWhere('provider', 'like', $term)
                ->orWhereHas('employee', fn (Builder $e) => $e->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)->orWhere('employee_number', 'like', $term)));
        }

        $page = $query->orderByRaw('expires_on is null')->orderBy('expires_on')->orderByDesc('id')->paginate(20);

        return ApiResponse::page($page, fn (TrainingRecord $r) => $this->present($request, $r, $today));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $user = $request->user();
        $requested = $request->integer('employee_id') ?: null;

        if ($requested !== null && $requested !== $user->employee?->id) {
            $this->permit(PermissionName::TrainingManage);
            $employee = Employee::query()->visibleTo($user)->findOrFail($requested);
        } else {
            $employee = $user->employee ?? throw ValidationException::withMessages([
                'title' => ['No employee record is linked to your account. Ask HR to link it.'],
            ]);
        }

        $record = $this->training->create($user, $employee, $data, $request->file('certificate'));
        $message = $record->status === 'verified' ? 'Training recorded.' : 'Training sent to HR for checking.';

        return ApiResponse::success($this->present($request, $record->fresh('employee.department')), $message, 201);
    }

    public function update(Request $request, int $record): JsonResponse
    {
        $found = $this->find($request, $record);
        abort_unless($found->isOwnedBy($request->user()) || $this->training->manages($request->user(), $found->employee), 403);
        $record = $this->training->update($request->user(), $found, $this->validated($request), $request->file('certificate'));

        return ApiResponse::success($this->present($request, $record->fresh('employee.department')), 'Training record saved.');
    }

    public function verify(Request $request, int $record): JsonResponse
    {
        return $this->review($request, $record, true);
    }

    public function reject(Request $request, int $record): JsonResponse
    {
        return $this->review($request, $record, false);
    }

    public function destroy(Request $request, int $record): JsonResponse
    {
        $found = $this->find($request, $record);
        abort_unless($found->isOwnedBy($request->user()) || $this->training->manages($request->user(), $found->employee), 403);
        $this->training->delete($request->user(), $found);

        return ApiResponse::success(message: 'Training record removed.');
    }

    public function certificate(Request $request, int $record, AuditLogger $audit): StreamedResponse
    {
        $found = $this->find($request, $record);
        abort_unless($found->certificate_path, 404);
        $audit->record('training.certificate_downloaded', $found);

        return PrivateFiles::download($found->certificate_path, $found->certificate_name);
    }

    private function review(Request $request, int $id, bool $verify): JsonResponse
    {
        $found = $this->find($request, $id);
        abort_unless($this->training->manages($request->user(), $found->employee), 403);
        $data = $request->validate(['note' => [$verify ? 'nullable' : 'required', 'string', 'max:500']]);
        $record = $this->training->review($request->user(), $found, $verify, $data['note'] ?? null);

        return ApiResponse::success($this->present($request, $record->fresh('employee.department')),
            $verify ? 'Training verified.' : 'Training record not accepted.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'employee_id' => ['nullable', 'integer'],
            'title' => ['required', 'string', 'max:200'],
            'provider' => ['nullable', 'string', 'max:200'],
            'kind' => ['required', Rule::in(TrainingRecord::KINDS)],
            'completed_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:completed_on'],
            'certificate_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'certificate' => PrivateFiles::rules(required: false),
        ]);

        return array_diff_key($data, array_flip(['employee_id', 'certificate']));
    }

    /** Records outside the caller's scope are reported as missing. */
    private function find(Request $request, int $id): TrainingRecord
    {
        return TrainingRecord::query()->visibleTo($request->user())->with('employee.department')->findOrFail($id);
    }

    private function present(Request $request, TrainingRecord $r, ?string $today = null): array
    {
        $user = $request->user();
        $today ??= app(ExpiryService::class)->today()->toDateString();
        $own = $r->isOwnedBy($user);
        $hr = $this->training->manages($user, $r->employee);

        return [
            'id' => $r->id,
            'reference' => $r->reference(),
            'employee' => [
                'id' => $r->employee->id, 'reference' => $r->employee->reference(),
                'full_name' => $r->employee->full_name, 'employee_number' => $r->employee->employee_number,
                'department' => $r->employee->department?->name,
            ],
            'title' => $r->title,
            'provider' => $r->provider,
            'kind' => $r->kind,
            'completed_on' => $r->completed_on?->format('Y-m-d'),
            'expires_on' => $r->expires_on?->format('Y-m-d'),
            'expired' => $r->expires_on !== null && $r->expires_on->format('Y-m-d') < $today,
            'certificate_number' => $r->certificate_number,
            'notes' => $r->notes,
            'certificate_name' => $r->certificate_name,
            'status' => $r->status,
            'review_note' => $r->review_note,
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'abilities' => [
                'edit' => $hr || ($own && $r->status !== 'verified'),
                'review' => $hr && $r->status === 'pending',
                'delete' => $hr || ($own && $r->status !== 'verified'),
            ],
        ];
    }
}
