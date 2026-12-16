<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The scale offered to cycles opened from now on. HR edits it.
        Schema::create('performance_rating_levels', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('value')->unique();
            $table->string('label', 80);
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('performance_cycles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->date('starts_on');
            $table->date('ends_on');
            // When HR would like the reviews finished.
            $table->date('due_on')->nullable();
            // draft, open or closed
            $table->string('status', 20)->default('draft')->index();
            // A copy of the scale taken on opening, so old ratings keep their meaning.
            $table->json('scale')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('performance_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('performance_cycle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('title', 200);
            $table->string('description', 1000)->nullable();
            $table->string('measure', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['performance_cycle_id', 'department_id']);
        });

        Schema::create('performance_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('performance_cycle_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            // planning, self, supervisor, head, hr, completed or cancelled
            $table->string('stage', 20)->default('planning')->index();
            // Why the review was sent back to the current stage.
            $table->string('return_reason', 1000)->nullable();

            $table->text('self_summary')->nullable();
            $table->decimal('self_score', 4, 2)->nullable();
            $table->foreignId('self_submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('self_submitted_at')->nullable();

            $table->text('supervisor_summary')->nullable();
            $table->decimal('supervisor_score', 4, 2)->nullable();
            $table->foreignId('supervisor_submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('supervisor_submitted_at')->nullable();

            $table->text('head_comment')->nullable();
            $table->foreignId('head_submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('head_submitted_at')->nullable();

            $table->text('hr_comment')->nullable();
            $table->decimal('final_score', 4, 2)->nullable();
            $table->string('final_rating', 80)->nullable();
            $table->foreignId('finalised_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();

            $table->unique(['performance_cycle_id', 'employee_id']);
            $table->index(['employee_id', 'stage']);
        });

        Schema::create('performance_objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('performance_review_id')->constrained()->cascadeOnDelete();
            // objective or kpi
            $table->string('kind', 20);
            $table->string('title', 200);
            $table->string('description', 1000)->nullable();
            $table->string('measure', 300)->nullable();
            $table->unsignedTinyInteger('weight');
            $table->foreignId('performance_target_id')->nullable()->constrained()->nullOnDelete();
            $table->string('result', 1000)->nullable();
            $table->unsignedTinyInteger('self_rating')->nullable();
            $table->string('self_comment', 1000)->nullable();
            $table->unsignedTinyInteger('supervisor_rating')->nullable();
            $table->string('supervisor_comment', 1000)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('performance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('performance_review_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->string('comment', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_events');
        Schema::dropIfExists('performance_objectives');
        Schema::dropIfExists('performance_reviews');
        Schema::dropIfExists('performance_targets');
        Schema::dropIfExists('performance_cycles');
        Schema::dropIfExists('performance_rating_levels');
    }
};
