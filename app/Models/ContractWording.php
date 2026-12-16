<?php

namespace App\Models;

use App\Enums\PermissionName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The text of one contract, prepared from an approved template. Status changes
 * only through ContractWordingService. What was issued is kept word for word.
 */
class ContractWording extends Model
{
    protected $fillable = ['body', 'salary', 'additional_terms'];

    protected $attributes = [
        'status' => 'preparing', 'body' => null, 'salary' => null, 'additional_terms' => null, 'content' => null,
        'signature' => null, 'approved_by' => null, 'approved_at' => null, 'approved_fingerprint' => null,
        'review_comment' => null,
        'issued_by' => null, 'issued_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'body' => 'encrypted', 'salary' => 'encrypted', 'additional_terms' => 'encrypted', 'content' => 'encrypted',
            'signature' => 'encrypted:array', 'approved_at' => 'datetime', 'issued_at' => 'datetime',
        ];
    }

    public function isIssued(): bool
    {
        return $this->status === 'issued';
    }

    /** Anything typed for this one person, edited text included, is checked by a second before issue. */
    public function needsApproval(): bool
    {
        return filled($this->salary) || filled($this->additional_terms) || $this->isEdited();
    }

    /** Whether HR changed the template's text for this one contract. */
    public function isEdited(): bool
    {
        return $this->body !== null;
    }

    /** The text to fill in: HR's edit for this contract, or the template as approved. */
    public function text(ContractTemplateVersion $version): string
    {
        return $this->body ?? $version->body;
    }

    /**
     * The wording quotes pay and personal numbers, so staff need the same
     * rights as for signed copies and personal details. The person concerned
     * sees it only once it has been issued.
     */
    public static function staffMayRead(User $user): bool
    {
        return $user->can(PermissionName::DocumentsView->value)
            && $user->can(PermissionName::EmployeesViewSensitive->value)
            && $user->canAny([PermissionName::ContractsView->value, PermissionName::ContractsManage->value]);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'employee_contract_id');
    }

    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(ContractTemplateVersion::class, 'contract_template_version_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
