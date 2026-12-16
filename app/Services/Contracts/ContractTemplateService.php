<?php

namespace App\Services\Contracts;

use App\Enums\PermissionName;
use App\Models\ContractTemplate;
use App\Models\ContractTemplateVersion;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\AuditLogger;
use App\Services\Notifier;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writing and approving reusable wording. A version goes draft, submitted,
 * approved; changing approved wording means a new version and a new approval.
 */
class ContractTemplateService
{
    public function __construct(
        private readonly MergeFields $fields,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    public function create(User $actor, array $data): ContractTemplate
    {
        return DB::transaction(function () use ($actor, $data) {
            $this->ensureFieldsValid($data['body']);
            $template = ContractTemplate::create([
                'name' => $data['name'], 'contract_type' => $data['contract_type'] ?? null,
            ]);
            $this->addVersion($template, 1, $data['body'], $actor);
            $this->audit->record('contract_template.created', $template, actor: $actor);

            return $template;
        });
    }

    public function update(User $actor, ContractTemplate $template, array $data): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template, ContractTemplateVersion $version) use ($actor, $data) {
            $template->fill(['name' => $data['name'], 'contract_type' => $data['contract_type'] ?? null]);

            if ($template->isDirty('contract_type') && $this->everApproved($template)) {
                $this->fail('contract_type', 'The type is fixed once wording has been approved.');
            }

            if ($data['body'] !== $version->body) {
                if ($version->status !== 'draft') {
                    $this->fail('body', $version->status === 'submitted'
                        ? 'This wording is waiting for approval. Have it returned before changing it.'
                        : 'Approved wording is not edited. Start a new version.');
                }

                $this->ensureFieldsValid($data['body']);
                $version->body = $data['body'];
                $version->author_ids = $this->authors($version->author_ids, $actor);
                $version->save();
            }

            $template->save();
            $this->audit->record('contract_template.edited', $template, actor: $actor);
        });
    }

    public function startVersion(User $actor, ContractTemplate $template): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template, ContractTemplateVersion $version) use ($actor) {
            $this->ensureInUse($template);

            if ($version->status !== 'approved') {
                $this->fail('template', 'A new version is already being prepared.');
            }

            $this->addVersion($template, $version->version + 1, $version->body, $actor);
            $this->audit->record('contract_template.version_started', $template, actor: $actor);
        });
    }

    /** Drops an unapproved new version, leaving the approved one in use. */
    public function discardVersion(User $actor, ContractTemplate $template): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template, ContractTemplateVersion $version) use ($actor) {
            if ($version->status !== 'draft' || $version->version === 1) {
                $this->fail('template', 'There is no new version to discard.');
            }

            $version->delete();
            $this->audit->record('contract_template.version_discarded', $template, actor: $actor);
        });
    }

    public function submit(User $actor, ContractTemplate $template): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template, ContractTemplateVersion $version) use ($actor) {
            $this->ensureInUse($template);

            if ($version->status !== 'draft') {
                $this->fail('template', 'Only a draft can be submitted.');
            }

            $this->ensureSubmittable($version);
            $version->forceFill([
                'status' => 'submitted', 'submitted_by' => $actor->id, 'submitted_at' => now(),
                'author_ids' => $this->authors($version->author_ids, $actor), 'review_comment' => null,
            ])->save();
            $this->audit->record('contract_template.submitted', $template, new: ['version' => $version->version], actor: $actor);

            $this->notifier->send(
                User::permission(PermissionName::ContractTemplatesApprove->value)->get()
                    ->reject(fn (User $u) => $version->wroteIt($u)),
                new AppNotification('expiry', 'Contract template to approve',
                    'Contract wording is waiting for your approval.', $this->link($template)),
            );
        });
    }

    /** Who needs nobody else to approve wording they wrote. */
    public function approvesAlone(User $user): bool
    {
        return $user->canAny([PermissionName::ContractsApproveAlone->value, PermissionName::ContractsOverride->value]);
    }

    private function ensureSubmittable(ContractTemplateVersion $version): void
    {
        $this->ensureFieldsValid($version->body);
    }

    /** Stands for what an approver is shown: the text and the type of contract it is for. */
    public function fingerprint(ContractTemplate $template, ContractTemplateVersion $version): string
    {
        return hash('sha256', json_encode([$version->id, $version->body, $template->contract_type]));
    }

    /** @param string $seen the fingerprint of the text the approver was shown */
    public function approve(User $actor, ContractTemplate $template, ?string $note, string $seen): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template, ContractTemplateVersion $version) use ($actor, $note, $seen) {
            $this->ensureInUse($template);

            // Someone who approves alone may approve a draft straight away, with the same checks as sending it.
            if ($version->status === 'draft' && $this->approvesAlone($actor)) {
                $this->ensureSubmittable($version);
                $version->forceFill(['submitted_by' => $actor->id, 'submitted_at' => now()]);
            } else {
                $this->ensureAwaiting($version);
            }

            if (! hash_equals($this->fingerprint($template, $version), $seen)) {
                $this->fail('template', 'This wording changed after you opened it. Reload the page and read it again.');
            }

            if ($version->wroteIt($actor) && ! $this->approvesAlone($actor)) {
                $this->fail('template', 'Someone who did not write this wording must approve it.');
            }

            $template->versions()->where('status', 'approved')->update(['status' => 'superseded']);
            $version->forceFill([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'review_comment' => $note,
            ])->save();
            $this->audit->record('contract_template.approved', $template, new: ['version' => $version->version], actor: $actor);

            if ($version->submitted_by !== $actor->id) {
                $this->tellSubmitter($template, $version, 'Contract template approved', 'Your contract wording has been approved.');
            }
        });
    }

    public function sendBack(User $actor, ContractTemplate $template, string $comment): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template, ContractTemplateVersion $version) use ($actor, $comment) {
            $this->ensureAwaiting($version);
            $version->forceFill(['status' => 'draft', 'review_comment' => $comment])->save();
            $this->audit->record('contract_template.returned', $template, new: ['version' => $version->version], actor: $actor);
            $this->tellSubmitter($template, $version, 'Contract template returned', 'Contract wording was sent back for changes.');
        });
    }

    /** A retired template can no longer be used. Contracts issued from it keep their wording. */
    public function setRetired(User $actor, ContractTemplate $template, bool $retired): ContractTemplate
    {
        return $this->locked($template, function (ContractTemplate $template) use ($actor, $retired) {
            $template->forceFill(['retired_at' => $retired ? now() : null])->save();
            $this->audit->record($retired ? 'contract_template.retired' : 'contract_template.restored', $template, actor: $actor);
        });
    }

    public function delete(User $actor, ContractTemplate $template): void
    {
        DB::transaction(function () use ($actor, $template) {
            $template = ContractTemplate::lockForUpdate()->findOrFail($template->id);

            if ($this->everApproved($template)) {
                $this->fail('template', 'Approved wording is kept. Retire the template instead.');
            }

            $this->audit->record('contract_template.deleted', $template, old: ['name' => $template->name], actor: $actor);
            $template->delete();
        });
    }

    /** Runs a change with the template locked, handing over its newest version. */
    private function locked(ContractTemplate $template, Closure $change): ContractTemplate
    {
        return DB::transaction(function () use ($template, $change) {
            $template = ContractTemplate::lockForUpdate()->findOrFail($template->id);
            $change($template, $template->versions()->lockForUpdate()->firstOrFail());

            return $template;
        });
    }

    private function everApproved(ContractTemplate $template): bool
    {
        return $template->versions()->whereIn('status', ['approved', 'superseded'])->exists();
    }

    private function addVersion(ContractTemplate $template, int $number, string $body, User $actor): void
    {
        $version = new ContractTemplateVersion(['body' => $body]);
        $version->forceFill([
            'contract_template_id' => $template->id, 'version' => $number, 'author_ids' => [$actor->id],
        ])->save();
    }

    /** @return list<int> */
    private function authors(array $ids, User $actor): array
    {
        return array_values(array_unique([...$ids, $actor->id]));
    }

    private function ensureFieldsValid(string $body): void
    {
        if ($problems = $this->fields->problems($body)) {
            throw ValidationException::withMessages(['body' => $problems]);
        }
    }

    private function ensureInUse(ContractTemplate $template): void
    {
        if ($template->retired_at !== null) {
            $this->fail('template', 'This template is retired.');
        }
    }

    private function ensureAwaiting(ContractTemplateVersion $version): void
    {
        if ($version->status !== 'submitted') {
            $this->fail('template', 'This wording is not waiting for approval.');
        }
    }

    private function tellSubmitter(ContractTemplate $template, ContractTemplateVersion $version, string $title, string $body): void
    {
        $this->notifier->send([User::find($version->submitted_by)],
            new AppNotification('expiry', $title, $body, $this->link($template)));
    }

    private function link(ContractTemplate $template): string
    {
        return "/contracts/templates/{$template->reference()}";
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
