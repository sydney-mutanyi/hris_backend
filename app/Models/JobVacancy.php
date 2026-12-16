<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobVacancy extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'VAC';

    /** Allowed status changes. */
    public const TRANSITIONS = [
        'draft' => ['published', 'closed'],
        'published' => ['applications_open', 'draft', 'closed'],
        'applications_open' => ['closed'],
        'closed' => ['applications_open'],
    ];

    protected $fillable = [
        'title', 'department_id', 'designation_id', 'description', 'requirements', 'positions',
        'employment_type', 'location', 'opens_on', 'closes_on',
    ];

    protected $attributes = [
        'status' => 'draft', 'designation_id' => null, 'requirements' => null, 'positions' => 1,
        'location' => null, 'opens_on' => null, 'closes_on' => null,
    ];

    protected function casts(): array
    {
        return ['positions' => 'integer', 'opens_on' => 'date:Y-m-d', 'closes_on' => 'date:Y-m-d'];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }
}
