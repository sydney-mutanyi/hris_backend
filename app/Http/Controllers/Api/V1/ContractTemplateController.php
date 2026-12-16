<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\ContractTemplate;
use App\Models\ContractTemplateVersion;
use App\Services\Contracts\ContractTemplateService;
use App\Services\Contracts\MergeFields;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The library of reusable contract wording. It holds no personal data. */
class ContractTemplateController extends Controller
{
    public function __construct(private readonly ContractTemplateService $templates) {}

    public function index(): JsonResponse
    {
        $this->mayRead();

        return ApiResponse::success(ContractTemplate::with('latest', 'approved')
            ->orderByRaw('retired_at IS NOT NULL')->orderBy('name')->get()
            ->map(fn (ContractTemplate $t) => $this->summary($t)));
    }

    public function fields(MergeFields $fields): JsonResponse
    {
        $this->mayRead();

        return ApiResponse::success([
            'fields' => $fields->catalogue(),
            'contract_types' => array_map(fn (EmploymentType $t) => ['value' => $t->value, 'label' => $t->label()],
                EmploymentType::cases()),
        ]);
    }

    public function show(ContractTemplate $contractTemplate): JsonResponse
    {
        $this->mayRead();

        return $this->detail($contractTemplate);
    }

    public function store(Request $request): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesManage);
        $template = $this->templates->create($request->user(), $this->validated($request));

        return $this->detail($template, 'Template saved as a draft.', 201);
    }

    public function update(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesManage);
        $template = $this->templates->update($request->user(), $contractTemplate,
            $this->validated($request, $contractTemplate));

        return $this->detail($template, 'Template saved.');
    }

    public function startVersion(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesManage);

        return $this->detail($this->templates->startVersion($request->user(), $contractTemplate),
            'New version started. The approved one stays in use until this is approved.');
    }

    public function discardVersion(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesManage);

        return $this->detail($this->templates->discardVersion($request->user(), $contractTemplate), 'New version discarded.');
    }

    public function submit(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesManage);

        return $this->detail($this->templates->submit($request->user(), $contractTemplate), 'Sent for approval.');
    }

    public function approve(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesApprove);
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
            'fingerprint' => ['required', 'string', 'size:64'],
        ]);

        return $this->detail($this->templates->approve($request->user(), $contractTemplate, $data['note'] ?? null,
            $data['fingerprint']), 'Approved. It can now be used for contracts.');
    }

    public function sendBack(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesApprove);
        $data = $request->validate(['comment' => ['required', 'string', 'max:1000']]);

        return $this->detail($this->templates->sendBack($request->user(), $contractTemplate, $data['comment']),
            'Returned for changes.');
    }

    public function retire(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesApprove);
        $data = $request->validate(['retired' => ['required', 'boolean']]);

        return $this->detail($this->templates->setRetired($request->user(), $contractTemplate, (bool) $data['retired']),
            $data['retired'] ? 'Template retired.' : 'Template back in use.');
    }

    public function destroy(Request $request, ContractTemplate $contractTemplate): JsonResponse
    {
        $this->permit(PermissionName::ContractTemplatesManage);
        $this->templates->delete($request->user(), $contractTemplate);

        return ApiResponse::success(message: 'Template deleted.');
    }

    private function mayRead(): void
    {
        $this->permit(PermissionName::ContractTemplatesManage, PermissionName::ContractTemplatesApprove,
            PermissionName::ContractsManage);
    }

    private function validated(Request $request, ?ContractTemplate $template = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('contract_templates', 'name')->ignore($template)],
            'contract_type' => ['nullable', Rule::enum(EmploymentType::class)],
            'body' => ['required', 'string', 'max:60000'],
        ]);
    }

    private function summary(ContractTemplate $template): array
    {
        return [
            'id' => $template->id,
            'reference' => $template->reference(),
            'name' => $template->name,
            'contract_type' => $template->contract_type,
            'retired' => $template->retired_at !== null,
            'approved_version' => $template->approved?->version,
            'latest_version' => $template->latest->version,
            'latest_status' => $template->latest->status,
        ];
    }

    private function detail(ContractTemplate $contractTemplate, string $message = 'OK', int $status = 200): JsonResponse
    {
        $template = ContractTemplate::with('latest', 'approved', 'versions.submitter', 'versions.approver')
            ->findOrFail($contractTemplate->id);
        $user = request()->user();
        $latest = $template->versions->first();
        $manage = $user->can(PermissionName::ContractTemplatesManage->value);
        $approve = $user->can(PermissionName::ContractTemplatesApprove->value);
        $live = $template->retired_at === null;
        $alone = $this->templates->approvesAlone($user);
        $unapproved = $template->versions->whereIn('status', ['approved', 'superseded'])->isEmpty();

        return ApiResponse::success([
            ...$this->summary($template),
            'type_locked' => ! $unapproved,
            // Sent back with an approval, to show which text was read.
            'fingerprint' => $this->templates->fingerprint($template, $latest),
            'versions' => $template->versions->map(fn (ContractTemplateVersion $v) => [
                'version' => $v->version, 'status' => $v->status, 'body' => $v->body,
                'submitted_by' => $v->submitter?->name, 'submitted_at' => $v->submitted_at?->toIso8601String(),
                'approved_by' => $v->approver?->name, 'approved_at' => $v->approved_at?->toIso8601String(),
                'review_comment' => $v->review_comment,
            ])->values(),
            // Why the person looking cannot approve, when that is the reason.
            'wrote_latest' => $latest->wroteIt($user),
            'abilities' => [
                'edit' => $manage && $latest->status !== 'submitted',
                'edit_body' => $manage && $live && $latest->status === 'draft',
                'new_version' => $manage && $live && $latest->status === 'approved',
                'discard_version' => $manage && $latest->status === 'draft' && $latest->version > 1,
                'submit' => $manage && $live && $latest->status === 'draft',
                'approve' => $approve && $live && ($latest->status === 'submitted'
                    ? ! $latest->wroteIt($user) || $alone
                    : $latest->status === 'draft' && $alone),
                // No sending for approval first: this person approves on their own.
                'approves_alone' => $approve && $alone,
                'return' => $approve && $latest->status === 'submitted',
                'retire' => $approve && ! $unapproved,
                'delete' => $manage && $unapproved,
            ],
        ], $message, $status);
    }
}
