<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobApplication extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'APP';

    public const STATUSES = ['submitted', 'under_review', 'shortlisted', 'interview_scheduled', 'selected', 'rejected'];

    /** Stages a person may move to by hand. Scheduling an interview sets its own. */
    public const TRANSITIONS = [
        'submitted' => ['under_review', 'rejected'],
        'under_review' => ['shortlisted', 'rejected'],
        'shortlisted' => ['selected', 'rejected'],
        'interview_scheduled' => ['shortlisted', 'selected', 'rejected'],
        'selected' => ['rejected'],
        'rejected' => ['under_review'],
    ];

    protected $fillable = ['job_vacancy_id', 'candidate_id', 'applied_on'];

    protected $attributes = ['status' => 'submitted', 'employee_id' => null];

    protected function casts(): array
    {
        return ['applied_on' => 'date:Y-m-d'];
    }

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(JobVacancy::class, 'job_vacancy_id');
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(ApplicationStageHistory::class)->orderBy('id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class)->orderBy('scheduled_at');
    }
}
