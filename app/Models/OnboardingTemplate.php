<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnboardingTemplate extends Model
{
    protected $fillable = ['name', 'department_id', 'is_active', 'is_self_service', 'self_service_days'];

    protected $attributes = ['department_id' => null, 'is_active' => true, 'is_self_service' => false, 'self_service_days' => null];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_self_service' => 'boolean', 'self_service_days' => 'integer'];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(OnboardingTemplateTask::class)->orderBy('position')->orderBy('id');
    }
}
