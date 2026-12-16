<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Interview extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'INT';

    protected $fillable = ['scheduled_at', 'duration_minutes', 'location', 'created_by'];

    protected $attributes = ['status' => 'scheduled', 'location' => null, 'duration_minutes' => 60];

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'duration_minutes' => 'integer'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(JobApplication::class, 'job_application_id');
    }

    public function panelists(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'interview_panelists');
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(InterviewFeedback::class);
    }
}
