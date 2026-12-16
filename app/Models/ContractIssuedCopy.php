<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A contract exactly as it was issued. Never changed, except to note that it was withdrawn. */
class ContractIssuedCopy extends Model
{
    public $timestamps = false;

    protected $attributes = ['logo_path' => null, 'withdrawn_by' => null, 'withdrawn_at' => null];

    protected function casts(): array
    {
        return [
            'content' => 'encrypted', 'signature' => 'encrypted:array',
            'issued_at' => 'datetime', 'withdrawn_at' => 'datetime',
        ];
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }
}
