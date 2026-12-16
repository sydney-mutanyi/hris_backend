<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One round of reviews, opened by HR when it chooses. */
class PerformanceCycle extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'CYC';

    protected $fillable = ['name', 'starts_on', 'ends_on', 'due_on'];

    protected $attributes = [
        'status' => 'draft', 'due_on' => null, 'scale' => null, 'opened_at' => null, 'closed_at' => null,
        'created_by' => null,
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d',
            'scale' => 'array', 'opened_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(PerformanceReview::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(PerformanceTarget::class);
    }
}
