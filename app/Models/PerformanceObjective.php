<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PerformanceObjective extends Model
{
    public const KINDS = ['objective', 'kpi'];

    // Ratings and comments are written only by the review workflow.
    protected $fillable = ['kind', 'title', 'description', 'measure', 'weight', 'performance_target_id', 'position'];

    protected $attributes = [
        'description' => null, 'measure' => null, 'performance_target_id' => null, 'result' => null,
        'self_rating' => null, 'self_comment' => null, 'supervisor_rating' => null, 'supervisor_comment' => null,
        'position' => 0,
    ];

    protected function casts(): array
    {
        return ['weight' => 'integer', 'self_rating' => 'integer', 'supervisor_rating' => 'integer'];
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(PerformanceTarget::class, 'performance_target_id');
    }
}
