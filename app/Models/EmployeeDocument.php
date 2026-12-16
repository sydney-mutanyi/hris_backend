<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeDocument extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'document_category_id', 'title', 'disk', 'path', 'original_name', 'mime_type',
        'size', 'checksum', 'issued_on', 'expires_on', 'replaces_id', 'uploaded_by', 'status',
    ];

    protected $attributes = ['status' => 'verified', 'issued_on' => null, 'expires_on' => null, 'replaces_id' => null, 'deleted_at' => null];

    /** Storage location is never sent to clients. */
    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return ['issued_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'size' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id');
    }

    /** Counted as part of the record: HR uploaded it, or HR has checked what the employee handed in. */
    public function scopeVerified(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), 'verified');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** The newer version, if this one has been replaced. */
    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }
}
