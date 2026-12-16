<?php

namespace App\Models;

use App\Enums\ApproverType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveApproval extends Model
{
    protected $fillable = ['sequence', 'approver_type', 'decision', 'decided_by', 'acted_as', 'comment', 'decided_at'];

    protected $attributes = [
        'decision' => 'pending', 'decided_by' => null, 'acted_as' => null, 'comment' => null, 'decided_at' => null,
    ];

    protected function casts(): array
    {
        return ['approver_type' => ApproverType::class, 'sequence' => 'integer', 'decided_at' => 'datetime'];
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
