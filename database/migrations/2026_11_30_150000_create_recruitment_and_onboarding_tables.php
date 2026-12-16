<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 30);
            $table->boolean('email')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'category']);
        });

        Schema::create('job_vacancies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->foreignId('designation_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('description');
            $table->text('requirements')->nullable();
            $table->unsignedSmallInteger('positions')->default(1);
            $table->string('employment_type', 30);
            $table->string('location', 150)->nullable();
            $table->string('status', 30)->default('draft')->index();
            $table->date('opens_on')->nullable();
            $table->date('closes_on')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('candidates', function (Blueprint $table) {
            $table->id();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email')->unique();
            $table->string('phone', 30)->nullable();
            $table->string('source', 100)->nullable();
            // Set when personal data has been removed on request or at end of retention.
            $table->timestamp('erased_at')->nullable();
            $table->timestamps();
        });

        Schema::create('candidate_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidate_id')->constrained()->restrictOnDelete();
            $table->string('title', 200);
            $table->string('path');
            $table->string('original_name');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('job_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_vacancy_id')->constrained()->restrictOnDelete();
            $table->foreignId('candidate_id')->constrained()->restrictOnDelete();
            $table->string('status', 30)->default('submitted')->index();
            $table->date('applied_on');
            // The employee record created from this application, once hired.
            $table->foreignId('employee_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['job_vacancy_id', 'candidate_id']);
        });

        Schema::create('application_stage_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_application_id')->constrained()->restrictOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('comment', 1000)->nullable();
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('interviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_application_id')->constrained()->restrictOnDelete();
            $table->dateTime('scheduled_at')->index();
            $table->unsignedSmallInteger('duration_minutes')->default(60);
            $table->string('location', 200)->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('interview_panelists', function (Blueprint $table) {
            $table->foreignId('interview_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->primary(['interview_id', 'user_id']);
        });

        Schema::create('interview_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('interview_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->string('recommendation', 20);
            $table->text('comments')->nullable();
            $table->timestamps();
            $table->unique(['interview_id', 'user_id']);
        });

        Schema::create('onboarding_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            // Null applies to every department.
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('onboarding_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('onboarding_template_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('description', 2000)->nullable();
            $table->string('category', 20);
            $table->string('type', 20);
            $table->string('assignee_type', 20);
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->smallInteger('due_offset_days')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
        });

        Schema::create('employee_onboarding', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('in_progress')->index();
            $table->date('started_on');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Copied from templates, so later template edits leave running checklists alone.
        Schema::create('employee_onboarding_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_onboarding_id')->constrained('employee_onboarding')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('description', 2000)->nullable();
            $table->string('category', 20);
            $table->string('type', 20);
            $table->string('assignee_type', 20);
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('due_on');
            $table->string('status', 20)->default('pending')->index();
            $table->string('notes', 1000)->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('item', 150);
            $table->string('serial_number', 100)->nullable();
            $table->string('notes', 500)->nullable();
            $table->date('assigned_on');
            $table->date('returned_on')->nullable();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['employee_equipment', 'employee_onboarding_tasks', 'employee_onboarding', 'onboarding_tasks',
            'onboarding_templates', 'interview_feedback', 'interview_panelists', 'interviews',
            'application_stage_histories', 'job_applications', 'candidate_documents', 'candidates',
            'job_vacancies', 'notification_preferences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
