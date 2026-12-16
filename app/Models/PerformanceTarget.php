<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a department aims to achieve in a cycle. Objectives may support it. */
class PerformanceTarget extends Model
{
    protected $fillable = ['department_id', 'title', 'description', 'measure'];

    protected $attributes = ['description' => null, 'measure' => null, 'created_by' => null];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(PerformanceCycle::class, 'performance_cycle_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
