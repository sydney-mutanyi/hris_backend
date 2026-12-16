<?php

namespace App\Services\Contracts;

use App\Enums\PermissionName;
use App\Models\Contract;
use App\Models\ContractIssuedCopy;
use App\Models\ContractTemplate;
use App\Models\ContractWording;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\AuditLogger;
use App\Services\Branding;
use App\Services\ContractService;
use Carbon\CarbonImmutable;
use App\Services\Notifier;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The wording of a draft contract: prepared from approved text, checked by a
 * second person if a salary or extra terms were typed in, then issued and kept.
 */
class ContractWordingService
{
    public function __construct(
        private readonly MergeFields $fields,
        private readonly EmployerDetails $employer,
        private readonly ContractService $contracts,
        private readonly Branding $branding,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Choosing or changing the wording starts it again, including any approval.
     * $body is HR's edit of the template text for this contract; null, or the
     * template's own text, keeps the template as approved.
     */
    public function save(User $actor, Contract $contract, int $templateId, ?string $salary, ?string $terms, ?string $body = null): void
    {
        $this->locked($contract, function (Contract $contract, ?ContractWording $wording) use ($actor, $templateId, $salary, $terms, $body) {
            if ($wording?->isIssued()) {
                $this->fail('wording', 'Withdraw the issued wording before changing it.');
            }

            $template = ContractTemplate::lockForUpdate()->find($templateId);
            $version = $template?->approved()->first();

            if ($version === null || $template->retired_at !== null) {
                $this->fail('template_id', 'Choose an approved template.');
            }

            if (! $template->suits($contract->contract_type)) {
                $this->fail('template_id', 'This template is for another type of contract.');
            }

            $body = $this->edited($body, $version->body);

            if ($body !== null && ($problems = $this->fields->problems($body))) {
                throw ValidationException::withMessages(['body' => $problems]);
            }

            $text = $body ?? $version->body;

            if (filled($salary) && ! in_array('salary', $this->fields->used($text), true)) {
                $this->fail('salary', $body === null
                    ? 'This template has no salary field, so the salary would be left out.'
                    : 'The text has no {{salary}} field, so the salary would be left out.');
            }

            $wording ??= new ContractWording;
            $wording->fill(['body' => $body, 'salary' => $salary, 'additional_terms' => $terms]);
            $wording->forceFill([
                'employee_contract_id' => $contract->id,
                'contract_template_version_id' => $version->id,
                'status' => $wording->needsApproval() ? 'awaiting_approval' : 'preparing',
                'prepared_by' => $actor->id,
                'approved_by' => null, 'approved_at' => null, 'approved_fingerprint' => null, 'review_comment' => null,
            ])->save();
            $this->record($contract, 'wording_prepared',
                "{$template->name}, version {$version->version}".($body !== null ? ', text edited for this contract' : ''), $actor);

            if ($wording->needsApproval() && ! $this->actsAlone($actor)) {
                $this->notifier->send(
                    User::permission(PermissionName::ContractTemplatesApprove->value)->get()
                        ->filter(fn (User $u) => $this->mayApprove($u, $contract, $actor->id)),
                    new AppNotification('expiry', 'Contract to check',
                        'A contract is waiting for your approval before it can be issued.', $this->link($contract)),
                );
            }
        });
    }

    /**
     * Who needs no second person for what they prepared: holders of
     * contracts.approve-alone (HR Administrators and the system administrator
     * by default) and of contracts.override.
     */
    public function actsAlone(User $user): bool
    {
        return $user->canAny([PermissionName::ContractsApproveAlone->value, PermissionName::ContractsOverride->value]);
    }

    /** Approving alone never covers one's own contract; only contracts.override does. */
    public function mayApprove(User $user, Contract $contract, int $preparedBy): bool
    {
        $contract->loadMissing('employee');

        return ! Contract::boundAsSubject($contract->employee, $user)
            && ($user->id !== $preparedBy || $this->actsAlone($user))
            && $user->can(PermissionName::ContractTemplatesApprove->value)
            && ContractWording::staffMayRead($user);
    }

    /** @param string $seen the fingerprint of the text the approver was shown */
    public function approve(User $actor, Contract $contract, string $seen): void
    {
        $this->decide($actor, $contract, 'approved', null, $seen);
    }

    public function sendBack(User $actor, Contract $contract, string $comment): void
    {
        $this->decide($actor, $contract, 'returned', $comment, null);
    }

    /**
     * Stands for everything in the contract as it reads now, apart from the day
     * of issue. An approval holds only while this stays the same.
     */
    public function fingerprint(Contract $contract, ContractWording $wording): string
    {
        $version = $wording->templateVersion()->firstOrFail();
        $result = $this->fields->render($wording->text($version), $contract, $wording->salary,
            $wording->additional_terms, CarbonImmutable::parse('2000-01-01'));

        return hash('sha256', json_encode([
            $version->id, $wording->salary, $result['content'], $this->signature($contract),
        ]));
    }

    /** Fills the template in, keeps the result word for word and shows it to the employee. */
    public function issue(User $actor, Contract $contract): void
    {
        $this->locked($contract, function (Contract $contract, ?ContractWording $wording) use ($actor) {
            if ($wording === null || $wording->isIssued()) {
                $this->fail('wording', $wording ? 'The wording is already issued.' : 'Prepare the wording first.');
            }

            $checked = ! $wording->needsApproval() || ($wording->status === 'approved'
                && hash_equals((string) $wording->approved_fingerprint, $this->fingerprint($contract, $wording)));

            if (! $checked && ! $actor->can(PermissionName::ContractsOverride->value)) {
                $this->fail('wording', match ($wording->status) {
                    'returned' => 'The wording was sent back. Change it first.',
                    'approved' => 'The contract has changed since it was approved. Choose Change and save it again for a new approval.',
                    default => 'It is waiting for a second person to approve it.',
                });
            }

            $version = $wording->templateVersion()->firstOrFail();
            $template = $version->template()->firstOrFail();

            if ($version->status !== 'approved' || $template->retired_at !== null) {
                $this->fail('wording', 'This template has since been changed or retired. Prepare the wording again.');
            }

            if (! $template->suits($contract->contract_type)) {
                $this->fail('wording', 'The template no longer matches the type of contract.');
            }

            $result = $this->fields->render($wording->text($version), $contract, $wording->salary,
                $wording->additional_terms, $this->contracts->today());

            if ($problems = $this->problems($result['missing'])) {
                throw ValidationException::withMessages(['wording' => $problems]);
            }

            $wording->forceFill([
                'status' => 'issued', 'content' => $result['content'], 'signature' => $this->signature($contract),
                'issued_by' => $actor->id, 'issued_at' => now(),
            ])->save();

            $copy = new ContractIssuedCopy;
            $copy->forceFill([
                'employee_contract_id' => $contract->id, 'contract_template_version_id' => $version->id,
                'content' => $wording->content, 'signature' => $wording->signature,
                'logo_path' => $this->branding->keepLogoCopy('contract-logos'),
                'issued_by' => $actor->id, 'issued_at' => $wording->issued_at,
            ])->save();
            // Left on record, so anyone looking later can tell.
            $this->record($contract, 'wording_issued', $checked ? null : 'Without a second approval', $actor);
            $this->tellEmployee($contract, 'Contract ready to read',
                'Your contract has been issued for you to read and sign.', $this->link($contract));
        });
    }

    /** Takes back wording that has not been signed, so it can be corrected. */
    public function withdraw(User $actor, Contract $contract): void
    {
        $this->locked($contract, function (Contract $contract, ?ContractWording $wording) use ($actor) {
            if (! $wording?->isIssued()) {
                $this->fail('wording', 'The wording has not been issued.');
            }

            $contract->issuedCopies()->whereNull('withdrawn_at')
                ->update(['withdrawn_at' => now(), 'withdrawn_by' => $actor->id]);
            $wording->forceFill([
                'status' => match (true) {
                    ! $wording->needsApproval() => 'preparing',
                    $wording->approved_fingerprint !== null => 'approved',
                    default => 'awaiting_approval',
                },
                'content' => null, 'signature' => null, 'issued_by' => null, 'issued_at' => null,
            ])->save();
            $this->record($contract, 'wording_withdrawn', null, $actor);
            $this->tellEmployee($contract, 'Contract withdrawn',
                'The contract issued to you has been withdrawn for changes.', '/');
        });
    }

    public function remove(User $actor, Contract $contract): void
    {
        $this->locked($contract, function (Contract $contract, ?ContractWording $wording) use ($actor) {
            if (! $wording || $wording->isIssued()) {
                $this->fail('wording', $wording ? 'Withdraw the issued wording first.' : 'There is no wording to remove.');
            }

            $wording->delete();
            $this->record($contract, 'wording_removed', null, $actor);
        });
    }

    /**
     * Everything that stands in the way of issuing, in words.
     *
     * @param  list<array{field: string, label: string, where: string}>  $missing
     * @return list<string>
     */
    public function problems(array $missing): array
    {
        $problems = array_map(fn (array $m) => "{$m['label']} is missing. Add it in {$m['where']}.", $missing);
        $employer = $this->employer->current();

        // The signature block needs these whether or not the text quotes them.
        foreach (['legal_name' => 'Employer legal name', 'signatory_name' => 'Signatory name',
            'signatory_title' => 'Signatory title'] as $key => $label) {
            if (blank($employer[$key])) {
                $problems[] = "{$label} is missing. Add it in Employer details under System settings.";
            }
        }

        return array_values(array_unique($problems));
    }

    /** HR's text, or null when it is the template's own, ignoring line endings and trailing space. */
    private function edited(?string $body, string $template): ?string
    {
        $tidy = fn (string $text) => rtrim(preg_replace('/[ \t]+$/m', '', str_replace(["\r\n", "\r"], "\n", $text)));

        if ($body === null || trim($body) === '') {
            return null;
        }

        return $tidy($body) === $tidy($template) ? null : $tidy($body);
    }

    /** Who signs, as it stands now. Kept with the wording once issued. */
    public function signature(Contract $contract): array
    {
        $contract->loadMissing('employee');
        $employer = $this->employer->current();

        return [
            'employer_name' => $employer['legal_name'],
            'signatory_name' => $employer['signatory_name'],
            'signatory_title' => $employer['signatory_title'],
            'employee_name' => $contract->employee->full_name,
        ];
    }

    private function decide(User $actor, Contract $contract, string $status, ?string $comment, ?string $seen): void
    {
        $this->locked($contract, function (Contract $contract, ?ContractWording $wording) use ($actor, $status, $comment, $seen) {
            if ($wording?->status !== 'awaiting_approval') {
                $this->fail('wording', 'Nothing is waiting for approval.');
            }

            if (! $this->mayApprove($actor, $contract, $wording->prepared_by)) {
                $this->fail('wording', Contract::boundAsSubject($contract->employee, $actor)
                    ? 'You cannot approve your own contract.'
                    : 'Someone who did not prepare this contract must approve it.');
            }

            $approved = $status === 'approved';
            $fingerprint = $approved ? $this->fingerprint($contract, $wording) : null;

            if ($approved && ! hash_equals($fingerprint, (string) $seen)) {
                $this->fail('wording', 'The contract changed after you opened it. Reload the page and read it again.');
            }

            $wording->forceFill([
                'status' => $status, 'review_comment' => $comment, 'approved_fingerprint' => $fingerprint,
                'approved_by' => $approved ? $actor->id : null, 'approved_at' => $approved ? now() : null,
            ])->save();
            $this->record($contract, $approved ? 'wording_approved' : 'wording_returned', null, $actor);
            $this->notifier->send([User::find($wording->prepared_by)], new AppNotification('expiry',
                $approved ? 'Contract approved' : 'Contract sent back',
                $approved ? 'The contract can now be issued.' : 'A contract was sent back for changes.',
                $this->link($contract)));
        });
    }

    /** Wording changes only while the contract is a draft, with the contract locked. */
    private function locked(Contract $contract, Closure $change): void
    {
        DB::transaction(function () use ($contract, $change) {
            $contract = Contract::lockForUpdate()->findOrFail($contract->id);

            if ($contract->status !== 'draft') {
                $this->fail('wording', 'The wording of a contract that is in force or closed cannot change.');
            }

            $change($contract, $contract->wording()->lockForUpdate()->first());
        });
    }

    private function record(Contract $contract, string $event, ?string $comment, User $actor): void
    {
        $contract->events()->create(['event' => $event, 'comment' => $comment, 'user_id' => $actor->id]);
        $this->audit->record("contract.{$event}", $contract, actor: $actor);
    }

    private function tellEmployee(Contract $contract, string $title, string $body, string $link): void
    {
        $contract->loadMissing('employee.user');
        $this->notifier->send([$contract->employee->user], new AppNotification('expiry', $title, $body, $link));
    }

    private function link(Contract $contract): string
    {
        return "/contracts/{$contract->reference()}";
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
