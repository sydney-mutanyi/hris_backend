<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_policies', function (Blueprint $table) {
            $table->boolean('allows_half_days')->default(true);
        });

        Schema::table('leave_applications', function (Blueprint $table) {
            // Leave may begin or finish at midday.
            $table->boolean('starts_midday')->default(false);
            $table->boolean('ends_midday')->default(false);
            // What was approved, kept when a recall shortens the leave.
            $table->date('original_end_date')->nullable();
            $table->boolean('original_ends_midday')->nullable();
            $table->decimal('original_days', 6, 2)->nullable();
            $table->timestamp('recalled_at')->nullable();
            $table->foreignId('recalled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('recall_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recalled_by');
            $table->dropColumn(['starts_midday', 'ends_midday', 'original_end_date', 'original_ends_midday',
                'original_days', 'recalled_at', 'recall_reason']);
        });

        Schema::table('leave_policies', fn (Blueprint $table) => $table->dropColumn('allows_half_days'));
    }
};
