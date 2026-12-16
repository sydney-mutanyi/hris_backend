<?php

namespace App\Models;

use App\Enums\LeaveEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only. */
class LeaveTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['leave_application_id', 'type', 'days', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['type' => LeaveEntry::class, 'days' => 'float', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Leave transactions cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Leave transactions cannot be deleted.'));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
