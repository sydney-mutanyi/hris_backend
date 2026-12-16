<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only. */
class EmploymentHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'change_type', 'changes', 'effective_on', 'reason', 'changed_by'];

    protected function casts(): array
    {
        // "changes" is also an Eloquent internal, so it is read with getAttribute().
        return ['changes' => 'array', 'effective_on' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Employment history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Employment history cannot be deleted.'));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
