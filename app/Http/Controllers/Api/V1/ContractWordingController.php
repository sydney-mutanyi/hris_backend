<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractIssuedCopy;
use App\Models\ContractTemplate;
use App\Models\ContractWording;
use App\Services\AuditLogger;
use App\Services\Branding;
use App\Services\ContractService;
use App\Services\Contracts\ContractPdf;
use App\Services\Contracts\ContractWordingService;
use App\Services\Contracts\MergeFields;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The text of one contract. See ContractWording::staffMayRead for who may see it. */
class ContractWordingController extends Controller
{
    public function __construct(
        private readonly ContractWordingService $wordings,
        private readonly MergeFields $fields,
        private readonly ContractService $contracts,
        private readonly Branding $branding,
        private readonly AuditLogger $audit,
        private readonly ContractPdf $pdfs,
    ) {}

    public function show(Request $request, Contract $contract): JsonResponse
    {
        $this->ensureReadable($request, $contract);

        if (! $contract->employee->isOwnedBy($request->user()) && $contract->wording()->exists()) {
            $this->audit->record('contract.wording_viewed', $contract);
        }

        return $this->detail($request, $contract);
    }

    /** Approved templates that suit this contract, and the one to suggest. */
    public function options(Request $request, Contract $contract): JsonResponse
    {
        $this->ensurePreparer($request, $contract);

        $templates = ContractTemplate::with('approved')->whereNull('retired_at')->whereHas('approved')
            ->orderBy('name')->get()
            ->filter(fn (ContractTemplate $t) => $t->suits($contract->contract_type))->values();

        // A renewal starts from whatever the previous term was written with.
        $previous = ContractWording::with('templateVersion')
            ->where('employee_contract_id', $contract->previous_contract_id ?? 0)->first();
        $suggested = $previous?->templateVersion->contract_template_id;

        return ApiResponse::success([
            'templates' => $templates->map(fn (ContractTemplate $t) => [
                'id' => $t->id, 'name' => $t->name, 'version' => $t->approved->version,
                'uses_salary' => in_array('salary', $this->fields->used($t->approved->body), true),
                // The starting point when HR edits the text for this one contract.
                'body' => $t->approved->body,
            ]),
            'fields' => $this->fields->catalogue(),
            'suggested_template_id' => $templates->contains('id', $suggested) ? $suggested : null,
        ]);
    }

    public function save(Request $request, Contract $contract): JsonResponse
    {
        $this->ensurePreparer($request, $contract);
        $alone = $this->wordings->actsAlone($request->user());
        $data = $request->validate([
            'template_id' => ['required', 'integer'],
            'body' => ['nullable', 'string', 'max:60000'],
            'salary' => ['nullable', 'string', 'max:300'],
            'additional_terms' => ['nullable', 'string', 'max:10000', 'not_regex:/\{\{|\}\}/'],
        ], [
            'additional_terms.not_regex' => 'Fields in double braces work only in the contract text. Type the words themselves.',
        ]);

        $this->wordings->save($request->user(), $contract, (int) $data['template_id'],
            $data['salary'] ?? null, $data['additional_terms'] ?? null, $data['body'] ?? null);

        $message = match (true) {
            ! $contract->wording()->firstOrFail()->needsApproval() => 'Wording prepared. Check it, then issue it.',
            $alone => 'Wording prepared. Check the preview, then approve and issue it.',
            default => 'Saved. A second person must approve it before issue.',
        };

        return $this->detail($request, $contract, $message);
    }

    public function approve(Request $request, Contract $contract): JsonResponse
    {
        $this->ensureApprover($request, $contract);
        $data = $request->validate(['fingerprint' => ['required', 'string', 'size:64']]);
        $this->wordings->approve($request->user(), $contract, $data['fingerprint']);

        return $this->detail($request, $contract, 'Approved. It can now be issued.');
    }

    /** One earlier issue, word for word. For HR only: a withdrawn copy is no longer the person's to read. */
    public function copy(Request $request, Contract $contract, int $copy): JsonResponse
    {
        abort_unless(! Contract::boundAsSubject($contract->employee, $request->user())
            && ContractWording::staffMayRead($request->user()), 403);
        $record = $contract->issuedCopies()->findOrFail($copy);
        $this->audit->record('contract.wording_copy_viewed', $contract, new: ['copy' => $record->id]);

        return ApiResponse::success([
            'id' => $record->id, 'content' => $record->content, 'signature' => $record->signature,
            'logo' => $this->branding->inline($record->logo_path),
            'issued_at' => $record->issued_at->toIso8601String(),
            'withdrawn_at' => $record->withdrawn_at?->toIso8601String(),
        ]);
    }

    /**
     * The contract as a PDF: the issued text as kept, or for HR a draft
     * marked as such, filled in from the records as they stand.
     */
    public function pdf(Request $request, Contract $contract): Response
    {
        $this->ensureReadable($request, $contract);
        $contract->loadMissing('employee');
        $wording = $contract->wording()->first();
        abort_if($wording === null, 404);

        if ($wording->isIssued()) {
            $copy = $contract->issuedCopies()->whereNull('withdrawn_at')->first();
            $bytes = $this->pdfs->render($wording->content, $wording->signature,
                $this->branding->inline($copy?->logo_path), $contract->reference(), $wording->issued_at, false);
        } else {
            $version = $wording->templateVersion()->firstOrFail();
            $result = $this->fields->render($wording->text($version), $contract, $wording->salary,
                $wording->additional_terms, $this->contracts->today());
            $bytes = $this->pdfs->render($result['content'], $this->wordings->signature($contract),
                $this->branding->inline($this->branding->current()['logo_path']), $contract->reference(), null, true);
        }

        $this->audit->record('contract.wording_downloaded', $contract, new: ['draft' => ! $wording->isIssued()]);

        return $this->pdfResponse($bytes, $contract, ! $wording->isIssued());
    }

    /** One earlier issue as a PDF. For HR only, as with reading it. */
    public function copyPdf(Request $request, Contract $contract, int $copy): Response
    {
        abort_unless(! Contract::boundAsSubject($contract->employee, $request->user())
            && ContractWording::staffMayRead($request->user()), 403);
        $record = $contract->issuedCopies()->findOrFail($copy);
        $this->audit->record('contract.wording_copy_downloaded', $contract, new: ['copy' => $record->id]);
        $bytes = $this->pdfs->render($record->content, $record->signature,
            $this->branding->inline($record->logo_path), $contract->reference(), $record->issued_at, $record->withdrawn_at !== null);

        return $this->pdfResponse($bytes, $contract, $record->withdrawn_at !== null);
    }

    private function pdfResponse(string $bytes, Contract $contract, bool $draft): Response
    {
        $contract->loadMissing('employee');
        $name = preg_replace('/[^A-Za-z0-9 .-]+/', '', ($draft ? 'DRAFT ' : '')
            ."Contract {$contract->reference()} {$contract->employee->full_name}").'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function sendBack(Request $request, Contract $contract): JsonResponse
    {
        $this->ensureApprover($request, $contract);
        $data = $request->validate(['comment' => ['required', 'string', 'max:1000']]);
        $this->wordings->sendBack($request->user(), $contract, $data['comment']);

        return $this->detail($request, $contract, 'Returned for changes.');
    }

    public function issue(Request $request, Contract $contract): JsonResponse
    {
        $this->ensurePreparer($request, $contract);
        $this->wordings->issue($request->user(), $contract);

        return $this->detail($request, $contract, 'Contract issued. Print it for signing.');
    }

    public function withdraw(Request $request, Contract $contract): JsonResponse
    {
        $this->ensurePreparer($request, $contract);
        $this->wordings->withdraw($request->user(), $contract);

        return $this->detail($request, $contract, 'Wording withdrawn. The employee can no longer open it.');
    }

    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        $this->ensurePreparer($request, $contract);
        $this->wordings->remove($request->user(), $contract);

        return $this->detail($request, $contract, 'Wording removed.');
    }

    /** Nobody prepares their own contract without contracts.override. */
    private function ensurePreparer(Request $request, Contract $contract): void
    {
        $this->permit(PermissionName::ContractsManage);
        abort_unless(! Contract::boundAsSubject($contract->employee, $request->user())
            && ContractWording::staffMayRead($request->user()), 403);
    }

    private function ensureApprover(Request $request, Contract $contract): void
    {
        $this->permit(PermissionName::ContractTemplatesApprove);
        abort_unless(! Contract::boundAsSubject($contract->employee, $request->user())
            && ContractWording::staffMayRead($request->user()), 403);
    }

    private function ensureReadable(Request $request, Contract $contract): void
    {
        if (Contract::boundAsSubject($contract->employee, $request->user())) {
            abort_unless($contract->wording()->where('status', 'issued')->exists(), 404);

            return;
        }

        abort_unless(ContractWording::staffMayRead($request->user()), 403);
    }

    private function detail(Request $request, Contract $contract, string $message = 'OK'): JsonResponse
    {
        $contract = Contract::with('employee.department', 'wording.preparer', 'wording.approver', 'wording.issuer')
            ->findOrFail($contract->id);
        $user = $request->user();
        $wording = $contract->wording;
        $own = Contract::boundAsSubject($contract->employee, $user);
        $alone = $this->wordings->actsAlone($user);
        // Only contracts.override may issue what nobody has approved.
        $override = $user->can(PermissionName::ContractsOverride->value);
        $draft = $contract->status === 'draft';
        $prepare = ! $own && $draft && $user->can(PermissionName::ContractsManage->value)
            && ContractWording::staffMayRead($user);
        // Someone who approves alone approves their own work, on the record, before issuing it.
        $decide = $draft && $wording?->status === 'awaiting_approval'
            && $this->wordings->mayApprove($user, $contract, $wording->prepared_by);
        $issue = $prepare && $wording !== null && ! $wording->isIssued()
            && ($override || in_array($wording->status, ['preparing', 'approved'], true));

        $data = [
            'contract' => [
                'id' => $contract->id, 'reference' => $contract->reference(), 'status' => $contract->status,
                'employee' => $contract->employee->full_name,
            ],
            'wording' => null,
            'content' => null,
            'signature' => null,
            // Null stands for the application's own logo.
            'logo' => null,
            'letterhead' => $this->pdfs->letterhead(),
            'fingerprint' => null,
            'copies' => $own ? [] : $contract->issuedCopies()->with('issuer', 'withdrawer')->get()
                ->map(fn (ContractIssuedCopy $c) => [
                    'id' => $c->id,
                    'issued_at' => $c->issued_at->toIso8601String(), 'issued_by' => $c->issuer->name,
                    'withdrawn_at' => $c->withdrawn_at?->toIso8601String(), 'withdrawn_by' => $c->withdrawer?->name,
                ])->values(),
            'problems' => [],
            'abilities' => [
                'prepare' => $prepare && ! $wording?->isIssued(),
                'approve' => $decide,
                // Nobody sends their own work back to themselves.
                'return' => $decide && $wording->prepared_by !== $user->id,
                'issue' => $issue,
                // Approving and issuing in one step, for someone who needs nobody else.
                'approve_and_issue' => $decide && $prepare && $alone,
                // Issuing now would skip the approval altogether.
                'unchecked' => $issue && $override && $wording->needsApproval() && $wording->status !== 'approved',
                'withdraw' => $prepare && $wording?->isIssued(),
                'remove' => $prepare && $wording !== null && ! $wording->isIssued(),
            ],
        ];

        if ($wording === null) {
            return ApiResponse::success($data, $message);
        }

        if ($wording->isIssued()) {
            $data['content'] = $wording->content;
            $data['signature'] = $wording->signature;
            $data['logo'] = $this->branding->inline(
                $contract->issuedCopies()->whereNull('withdrawn_at')->first()?->logo_path);
        } else {
            // A preview from the record as it stands today.
            $version = $wording->templateVersion()->firstOrFail();
            $result = $this->fields->render($wording->text($version), $contract, $wording->salary,
                $wording->additional_terms, $this->contracts->today());
            $data['content'] = $result['content'];
            $data['signature'] = $this->wordings->signature($contract);
            $data['logo'] = $this->branding->inline($this->branding->current()['logo_path']);
            $data['problems'] = $this->wordings->problems($result['missing']);

            if ($decide) {
                $data['fingerprint'] = $this->wordings->fingerprint($contract, $wording);
            } elseif (! $override && $wording->status === 'approved'
                && ! hash_equals((string) $wording->approved_fingerprint, $this->wordings->fingerprint($contract, $wording))) {
                $data['problems'][] = 'The contract has changed since it was approved. Choose Change and save it again for a new approval.';
            }
        }

        $data['wording'] = [
            'status' => $wording->status,
            'issued_at' => $wording->issued_at?->toIso8601String(),
        ];

        // How it was put together is HR's business, not part of the contract.
        if (! $own) {
            $version = $wording->templateVersion()->firstOrFail();
            $template = $version->template()->firstOrFail();
            $data['wording'] += [
                'template' => ['id' => $template->id, 'reference' => $template->reference(), 'name' => $template->name,
                    'version' => $version->version],
                // Null while the template's own text is used.
                'body' => $wording->body,
                'edited' => $wording->isEdited(),
                'salary' => $wording->salary,
                'additional_terms' => $wording->additional_terms,
                'review_comment' => $wording->review_comment,
                'prepared_by' => $wording->preparer->name,
                'approved_by' => $wording->approver?->name,
                'issued_by' => $wording->issuer?->name,
            ];
        }

        return ApiResponse::success($data, $message);
    }
}
