<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Onboarding extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'ONB';

    protected $table = 'employee_onboarding';

    protected $fillable = ['employee_id', 'started_on', 'created_by'];

    protected $attributes = ['status' => 'in_progress', 'completed_at' => null];

    protected function casts(): array
    {
        return ['started_on' => 'date:Y-m-d', 'completed_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(OnboardingTask::class, 'employee_onboarding_id')->orderBy('due_on')->orderBy('id');
    }
}
