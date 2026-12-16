<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnboardingTemplateTask extends Model
{
    public const CATEGORIES = ['hr', 'ict', 'finance', 'department'];

    public const TYPES = ['general', 'document', 'equipment', 'acknowledgement', 'orientation', 'profile'];

    public const ASSIGNEES = ['employee', 'manager', 'department_head', 'hr', 'user'];

    protected $table = 'onboarding_tasks';

    public $timestamps = false;

    protected $fillable = [
        'title', 'description', 'category', 'type', 'assignee_type', 'assignee_user_id', 'due_offset_days', 'position',
    ];

    protected $attributes = ['description' => null, 'assignee_user_id' => null, 'due_offset_days' => 0, 'position' => 0];

    protected function casts(): array
    {
        return ['due_offset_days' => 'integer'];
    }
}
