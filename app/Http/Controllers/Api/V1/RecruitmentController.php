<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Employee;
use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Enums\ProbationStatus;
use App\Http\Controllers\Controller;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\Interview;
use App\Models\JobApplication;
use App\Models\JobVacancy;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RecruitmentService;
use App\Support\ApiResponse;
use App\Support\PrivateFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Applicant information is limited to recruitment staff and assigned panel members. */
class RecruitmentController extends Controller
{
    public function __construct(
        private readonly RecruitmentService $recruitment,
        private readonly AuditLogger $audit,
    ) {}

    public function summary(): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentView);
        $counts = JobApplication::query()->groupBy('status')->selectRaw('status, COUNT(*) as total')
            ->toBase()->pluck('total', 'status');

        return ApiResponse::success([
            'active_vacancies' => JobVacancy::whereIn('status', ['published', 'applications_open'])->count(),
            'open_positions' => (int) JobVacancy::whereIn('status', ['published', 'applications_open'])->sum('positions'),
            'applications' => array_map(
                fn (string $s) => ['status' => $s, 'total' => (int) ($counts[$s] ?? 0)],
                JobApplication::STATUSES,
            ),
            'upcoming_interviews' => Interview::where('status', 'scheduled')->where('scheduled_at', '>=', now())->count(),
        ]);
    }

    public function vacancies(Request $request): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentView);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(JobVacancy::TRANSITIONS))],
            'department_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = JobVacancy::with('department')->withCount('applications')
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['department_id'] ?? null, fn ($q, $v) => $q->where('department_id', $v))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where('title', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->latest('id')->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::page($page, fn (JobVacancy $v) => $this->vacancy($v));
    }

    public function showVacancy(JobVacancy $vacancy): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentView);

        return ApiResponse::success($this->vacancy($vacancy->load('department')->loadCount('applications')));
    }

    public function saveVacancy(Request $request, ?JobVacancy $vacancy = null): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('is_active', true)],
            'designation_id' => ['nullable', 'integer', Rule::exists('designations', 'id')],
            'description' => ['required', 'string', 'max:10000'],
            'requirements' => ['nullable', 'string', 'max:10000'],
            'positions' => ['required', 'integer', 'between:1,500'],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'location' => ['nullable', 'string', 'max:150'],
            'opens_on' => ['nullable', 'date_format:Y-m-d'],
            'closes_on' => ['nullable', 'date_format:Y-m-d',
                ...($request->filled('opens_on') ? ['after_or_equal:opens_on'] : [])],
        ]);

        $creating = $vacancy === null;
        $vacancy ??= new JobVacancy;
        $vacancy->fill($data);

        if ($creating) {
            $vacancy->created_by = $request->user()->id;
        }

        $vacancy->save();
        $this->audit->record($creating ? 'vacancy.created' : 'vacancy.updated', $vacancy);

        return ApiResponse::success($this->vacancy($vacancy->load('department')->loadCount('applications')),
            $creating ? 'Vacancy created.' : 'Vacancy updated.', $creating ? 201 : 200);
    }

    public function vacancyStatus(Request $request, JobVacancy $vacancy): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(JobVacancy::TRANSITIONS))]]);
        $vacancy = $this->recruitment->setVacancyStatus($vacancy, $data['status']);

        return ApiResponse::success($this->vacancy($vacancy->load('department')->loadCount('applications')), 'Status updated.');
    }

    public function applications(Request $request): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentView);
        $filters = $request->validate([
            'vacancy_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(JobApplication::STATUSES)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = JobApplication::with('candidate', 'vacancy')
            ->when($filters['vacancy_id'] ?? null, fn ($q, $v) => $q->where('job_vacancy_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['search'] ?? null, function ($q, $v) {
                $term = '%'.addcslashes($v, '%_\\').'%';
                $q->whereHas('candidate', fn (Builder $c) => $c->where(fn (Builder $c) => $c
                    ->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('email', 'like', $term)));
            })
            ->latest('id')->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::page($page, fn (JobApplication $a) => $this->summaryOf($a));
    }

    public function apply(Request $request, JobVacancy $vacancy): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
            'source' => ['nullable', 'string', 'max:100'],
            'applied_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('app.org_timezone'))->toDateString()],
        ]);

        $application = $this->recruitment->apply($request->user(), $vacancy,
            array_diff_key($data, ['applied_on' => true]), $data['applied_on']);

        return $this->detail($application, 'Application recorded.', 201);
    }

    public function show(JobApplication $application): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentView);

        return $this->detail($application);
    }

    public function move(Request $request, JobApplication $application): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $data = $request->validate([
            'status' => ['required', Rule::in(JobApplication::STATUSES)],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $application = $this->recruitment->move($request->user(), $application, $data['status'], $data['comment'] ?? null);

        return $this->detail($application, 'Stage updated.');
    }

    public function schedule(Request $request, JobApplication $application): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $data = $request->validate([
            'scheduled_at' => ['required', 'date', 'after:now'],
            'duration_minutes' => ['required', 'integer', 'between:10,480'],
            'location' => ['nullable', 'string', 'max:200'],
            'panelists' => ['required', 'array', 'min:1', 'max:10'],
            'panelists.*' => ['integer', 'distinct'],
        ]);
        $this->recruitment->schedule($request->user(), $application, [
            ...array_diff_key($data, ['panelists' => true]),
            'scheduled_at' => Carbon::parse($data['scheduled_at'])->utc(),
        ], $data['panelists']);

        return $this->detail($application->refresh(), 'Interview scheduled.', 201);
    }

    public function hire(Request $request, JobApplication $application): JsonResponse
    {
        // Creating an employee needs both permissions.
        $this->permit(PermissionName::RecruitmentManage);
        $this->permit(PermissionName::EmployeesManage);

        $data = $request->validate([
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'designation_id' => ['required', 'integer', 'exists:designations,id'],
            'manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'probation_status' => ['required', Rule::enum(ProbationStatus::class)],
            'joined_on' => ['required', 'date_format:Y-m-d'],
            'account_email' => ['nullable', 'email', 'max:255'],
            'account_access' => ['sometimes', 'nullable', Rule::in(['invitation', 'temporary'])],
            'template_ids' => ['sometimes', 'array'],
            'template_ids.*' => ['integer', 'distinct'],
        ]);

        abort_if(! empty($data['account_email']) && ! $request->user()->can(PermissionName::EmployeesCreateAccount->value), 403);
        abort_if(! empty($data['template_ids']) && ! $request->user()->can(PermissionName::OnboardingManage->value), 403);

        $candidate = $application->candidate;
        $employee = [
            ...array_diff_key($data, ['account_email' => true, 'account_access' => true, 'template_ids' => true]),
            'first_name' => $candidate->first_name,
            'last_name' => $candidate->last_name,
        ];

        if ($request->user()->can(PermissionName::EmployeesViewSensitive->value)) {
            $employee += ['personal_email' => $candidate->email, 'personal_phone' => $candidate->phone];
        }

        $record = $this->recruitment->hire($request->user(), $application, $employee,
            isset($data['account_email']) ? mb_strtolower($data['account_email']) : null,
            $data['template_ids'] ?? [],
            ($data['account_access'] ?? null) === 'temporary');

        $response = $this->detail($application->refresh(), 'Employee record and sign-in account created.', 201);

        if ($record->issuedCredentials) {
            $body = $response->getData(true);
            $body['data']['credentials'] = $record->issuedCredentials;
            $response->setData($body);
        }

        return $response;
    }

    public function candidate(Request $request, Candidate $candidate): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        abort_if($candidate->erased_at !== null, 404);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('candidates', 'email')->ignore($candidate)],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
            'source' => ['nullable', 'string', 'max:100'],
        ]);
        $candidate->fill($data)->save();
        $this->audit->record('candidate.updated', $candidate);

        return ApiResponse::success(message: 'Applicant updated.');
    }

    public function erase(Request $request, Candidate $candidate): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        abort_if($candidate->erased_at !== null, 404);
        $this->recruitment->erase($request->user(), $candidate);

        return ApiResponse::success(message: 'Personal data erased.');
    }

    public function uploadDocument(Request $request, Candidate $candidate): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        abort_if($candidate->erased_at !== null, 404);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'file' => PrivateFiles::rules()]);
        $stored = PrivateFiles::store($request->file('file'), "candidate-documents/{$candidate->id}");

        $document = $candidate->documents()->create([
            'title' => $data['title'], 'path' => $stored['path'], 'original_name' => $stored['name'],
            'uploaded_by' => $request->user()->id,
        ]);
        $this->audit->record('candidate.document_uploaded', $document);

        return ApiResponse::success($this->document($document), 'Document uploaded.', 201);
    }

    public function downloadDocument(Request $request, Candidate $candidate, int $document): StreamedResponse
    {
        // Panel members may read the papers of people they are interviewing.
        abort_unless($request->user()->can(PermissionName::RecruitmentView->value)
            || $this->isPanelFor($request->user(), $candidate), 403);
        $record = $candidate->documents()->findOrFail($document);
        $this->audit->record('candidate.document_downloaded', $record);

        return PrivateFiles::download($record->path, $record->original_name);
    }

    public function deleteDocument(Candidate $candidate, int $document): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $record = $candidate->documents()->findOrFail($document);
        $this->audit->record('candidate.document_removed', $record);
        $record->delete();
        PrivateFiles::delete($record->path);

        return ApiResponse::success(message: 'Document removed.');
    }

    /** People who can sit on an interview panel. */
    public function panelOptions(): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);

        return ApiResponse::success(User::where('is_active', true)->orderBy('name')->get(['id', 'name']));
    }

    private function isPanelFor(User $user, Candidate $candidate): bool
    {
        return Interview::where('status', '!=', 'cancelled')
            ->whereHas('panelists', fn ($q) => $q->whereKey($user->id))
            ->whereHas('application', fn ($q) => $q->where('candidate_id', $candidate->id))
            ->exists();
    }

    private function vacancy(JobVacancy $v): array
    {
        return [
            'reference' => $v->reference(),
            ...$v->only(['id', 'title', 'department_id', 'designation_id', 'description', 'requirements',
                'positions', 'employment_type', 'location', 'status']),
            'department' => $v->department->name,
            'opens_on' => $v->opens_on?->format('Y-m-d'),
            'closes_on' => $v->closes_on?->format('Y-m-d'),
            'applications_count' => (int) $v->applications_count,
            'next_statuses' => JobVacancy::TRANSITIONS[$v->status],
        ];
    }

    private function summaryOf(JobApplication $a): array
    {
        return [
            'id' => $a->id,
            'reference' => $a->reference(),
            'status' => $a->status,
            'applied_on' => $a->applied_on->format('Y-m-d'),
            'candidate' => ['id' => $a->candidate->id, 'name' => $a->candidate->full_name, 'email' => $a->candidate->email],
            'vacancy' => ['id' => $a->vacancy->id, 'reference' => $a->vacancy->reference(), 'title' => $a->vacancy->title],
        ];
    }

    private function document(CandidateDocument $d): array
    {
        return ['id' => $d->id, 'title' => $d->title, 'original_name' => $d->original_name];
    }

    private function detail(JobApplication $application, string $message = 'OK', int $status = 200): JsonResponse
    {
        $a = JobApplication::with('candidate.documents', 'vacancy', 'histories.author', 'interviews.panelists', 'interviews.feedback.author')
            ->findOrFail($application->id);

        return ApiResponse::success([
            ...$this->summaryOf($a),
            'candidate' => [
                ...$a->candidate->only(['id', 'first_name', 'last_name', 'email', 'phone', 'source']),
                'name' => $a->candidate->full_name,
                'erased' => $a->candidate->erased_at !== null,
                'documents' => $a->candidate->documents->map(fn ($d) => $this->document($d))->values(),
            ],
            'vacancy' => [
                'id' => $a->vacancy->id, 'reference' => $a->vacancy->reference(), 'title' => $a->vacancy->title,
                'department_id' => $a->vacancy->department_id, 'designation_id' => $a->vacancy->designation_id,
                'employment_type' => $a->vacancy->employment_type,
            ],
            'employee_id' => $a->employee_id,
            'employee_reference' => Employee::referenceFor($a->employee_id),
            'next_statuses' => $a->employee_id || $a->candidate->erased_at ? [] : JobApplication::TRANSITIONS[$a->status],
            'can_schedule' => ! $a->employee_id && ! $a->candidate->erased_at
                && in_array($a->status, ['shortlisted', 'interview_scheduled'], true),
            'history' => $a->histories->map(fn ($h) => [
                'id' => $h->id, 'from' => $h->from_status, 'to' => $h->to_status, 'comment' => $h->comment,
                'changed_by' => $h->author->name, 'created_at' => $h->created_at->toIso8601String(),
            ])->values(),
            'interviews' => $a->interviews->map(fn (Interview $i) => [
                'id' => $i->id, 'reference' => $i->reference(), 'status' => $i->status, 'location' => $i->location,
                'scheduled_at' => $i->scheduled_at->toIso8601String(), 'duration_minutes' => $i->duration_minutes,
                'panelists' => $i->panelists->pluck('name')->values(),
                'feedback' => $i->feedback->map(fn ($f) => [
                    'author' => $f->author->name, 'rating' => $f->rating,
                    'recommendation' => $f->recommendation, 'comments' => $f->comments,
                ])->values(),
            ])->values(),
        ], $message, $status);
    }
}
