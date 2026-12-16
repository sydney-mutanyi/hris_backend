<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One text of a template. Once approved it is never edited. */
class ContractTemplateVersion extends Model
{
    protected $fillable = ['body'];

    protected $attributes = [
        'status' => 'draft', 'submitted_by' => null, 'submitted_at' => null,
        'approved_by' => null, 'approved_at' => null, 'review_comment' => null,
    ];

    protected function casts(): array
    {
        return [
            'author_ids' => 'array', 'version' => 'integer',
            'submitted_at' => 'datetime', 'approved_at' => 'datetime',
        ];
    }

    public function wroteIt(User $user): bool
    {
        return in_array($user->id, $this->author_ids, true);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ContractTemplate::class, 'contract_template_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
