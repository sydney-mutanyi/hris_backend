<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Announcement extends Model
{
    protected $fillable = ['title', 'body', 'department_id', 'expires_on'];

    protected $attributes = ['department_id' => null, 'published_at' => null, 'expires_on' => null];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'expires_on' => 'date:Y-m-d'];
    }

    /** Published, unexpired and addressed to this person. */
    public function scopeCurrentFor(Builder $query, User $user): void
    {
        $departments = [];
        $id = $user->employee?->department_id;
        $seen = [];

        // An announcement to a department also reaches the departments beneath it.
        while ($id !== null && ! isset($seen[$id])) {
            $seen[$id] = true;
            $departments[] = $id;
            $id = Department::whereKey($id)->value('parent_id');
        }

        $query->whereNotNull('published_at')
            ->where(fn ($q) => $q->whereNull('expires_on')
                ->orWhereDate('expires_on', '>=', now(config('app.org_timezone'))->toDateString()))
            ->where(fn ($q) => $q->whereNull('department_id')->orWhereIn('department_id', $departments));
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
