<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One line of a case's history. Added, never changed or removed. */
class CaseEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['kind', 'body', 'visible_to_employee'];

    protected $attributes = ['body' => null, 'visible_to_employee' => false, 'attachment_path' => null, 'attachment_name' => null];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'visible_to_employee' => 'boolean', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Case history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Case history cannot be removed.'));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
