<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * New starters now fill in their own details. Only the task as it was first
     * seeded is changed: a checklist HR has edited is left as HR set it.
     */
    public function up(): void
    {
        DB::table('onboarding_tasks')
            ->where('title', 'Complete employee details')->where('type', 'general')->where('assignee_type', 'hr')
            ->update(['type' => 'profile', 'assignee_type' => 'employee']);
    }

    public function down(): void
    {
        DB::table('onboarding_tasks')
            ->where('title', 'Complete employee details')->where('type', 'profile')->where('assignee_type', 'employee')
            ->update(['type' => 'general', 'assignee_type' => 'hr']);
    }
};
