<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\HrRequest;
use App\Services\AuditLogger;
use App\Services\HrRequestService;
use App\Support\ApiResponse;
use App\Support\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HrRequestController extends Controller
{
    public function __construct(private readonly HrRequestService $requests) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['mine', 'all'])],
            'status' => ['nullable', Rule::in(HrRequest::STATUSES)],
            'type' => ['nullable', Rule::in(HrRequest::TYPES)],
        ]);
        $user = $request->user();
        $all = ($filters['view'] ?? 'mine') === 'all';

        if ($all) {
            $this->permit(PermissionName::RequestsProcess);
        }

        $page = HrRequest::query()->visibleTo($user)->with('employee.department')
            ->when(! $all, fn ($q) => $q->where('employee_id', $user->employee?->id ?? 0))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->latest('id')->paginate(20);

        return ApiResponse::page($page, fn (HrRequest $r) => $this->summary($r));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(HrRequest::TYPES)],
            'subject' => ['required', 'string', 'max:200'],
            'details' => ['required', 'string', 'max:5000'],
            'attachment' => PrivateFiles::rules(required: false),
        ]);
        $employee = $request->user()->employee;

        if (! $employee) {
            throw ValidationException::withMessages([
                'subject' => ['No employee record is linked to your account. Ask HR to link it.'],
            ]);
        }

        $record = $this->requests->submit($employee,
            array_diff_key($data, ['attachment' => true]), $request->file('attachment'));

        return $this->detail($request, $record, 'Request sent to HR.', 201);
    }

    public function show(Request $request, int $hrRequest): JsonResponse
    {
        return $this->detail($request, $this->find($request, $hrRequest));
    }

    public function status(Request $request, int $hrRequest): JsonResponse
    {
        $record = $this->find($request, $hrRequest);
        $this->ensureHandler($request, $record);
        $data = $request->validate(['status' => ['required', Rule::in(HrRequest::STATUSES)]]);
        $record = $this->requests->setStatus($request->user(), $record, $data['status']);

        return $this->detail($request, $record, 'Status updated.');
    }

    public function cancel(Request $request, int $hrRequest): JsonResponse
    {
        $record = $this->find($request, $hrRequest);
        abort_unless($this->isOwn($request, $record), 403);

        return $this->detail($request, $this->requests->cancel($record), 'Request cancelled.');
    }

    public function comment(Request $request, int $hrRequest): JsonResponse
    {
        $record = $this->find($request, $hrRequest);
        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'is_internal' => ['sometimes', 'boolean'],
        ]);
        $handler = $this->handles($request, $record);
        $internal = $request->boolean('is_internal');
        abort_if($internal && ! $handler, 403);

        $this->requests->comment($request->user(), $record, $data['body'], $internal, $handler);

        return $this->detail($request, $record, 'Comment added.', 201);
    }

    public function respond(Request $request, int $hrRequest): JsonResponse
    {
        $record = $this->find($request, $hrRequest);
        $this->ensureHandler($request, $record);
        $request->validate(['file' => PrivateFiles::rules()]);
        $this->requests->respond($request->user(), $record, $request->file('file'));

        return $this->detail($request, $record, 'Document attached.');
    }

    public function download(Request $request, int $hrRequest, string $which, AuditLogger $audit): StreamedResponse
    {
        $record = $this->find($request, $hrRequest);
        $audit->record('request.document_downloaded', $record);

        return $which === 'response'
            ? PrivateFiles::download($record->response_path, $record->response_name)
            : PrivateFiles::download($record->attachment_path, $record->attachment_name);
    }

    /** Requests outside the caller's scope are reported as missing. */
    private function find(Request $request, int $id): HrRequest
    {
        return HrRequest::query()->visibleTo($request->user())->with('employee.user')->findOrFail($id);
    }

    private function isOwn(Request $request, HrRequest $record): bool
    {
        return $record->employee->user_id === $request->user()->id;
    }

    private function handles(Request $request, HrRequest $record): bool
    {
        return ! $this->isOwn($request, $record)
            && $request->user()->can(PermissionName::RequestsProcess->value);
    }

    private function ensureHandler(Request $request, HrRequest $record): void
    {
        abort_unless($this->handles($request, $record), 403);
    }

    private function summary(HrRequest $r): array
    {
        return [
            'id' => $r->id, 'reference' => $r->reference(), 'type' => $r->type, 'subject' => $r->subject, 'status' => $r->status,
            'employee' => ['id' => $r->employee->id, 'reference' => $r->employee->reference(), 'full_name' => $r->employee->full_name,
                'department' => $r->employee->department->name],
            'created_at' => $r->created_at->toIso8601String(),
        ];
    }

    private function detail(Request $request, HrRequest $record, string $message = 'OK', int $status = 200): JsonResponse
    {
        $r = HrRequest::with('employee.department', 'employee.user', 'handler', 'comments.author')->findOrFail($record->id);
        $handler = $this->handles($request, $r);
        $own = $this->isOwn($request, $r);

        return ApiResponse::success([
            ...$this->summary($r),
            'details' => $r->details,
            'handled_by' => $r->handler?->name,
            'attachment_name' => $r->attachment_name,
            'response_name' => $r->response_name,
            'comments' => $r->comments->filter(fn ($c) => $handler || ! $c->is_internal)->map(fn ($c) => [
                'id' => $c->id, 'author' => $c->author->name, 'body' => $c->body,
                'is_internal' => $c->is_internal, 'created_at' => $c->created_at->toIso8601String(),
            ])->values(),
            'next_statuses' => $handler ? HrRequest::TRANSITIONS[$r->status] : [],
            'abilities' => [
                'handle' => $handler,
                'cancel' => $own && $r->isOpen(),
                'comment' => ($own || $handler) && $r->status !== 'cancelled',
            ],
        ], $message, $status);
    }
}
