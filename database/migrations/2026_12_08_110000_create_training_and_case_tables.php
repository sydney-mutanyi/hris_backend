<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('title', 200);
            $table->string('provider', 200)->nullable();
            $table->string('kind', 20);
            $table->date('completed_on')->nullable();
            $table->date('expires_on')->nullable()->index();
            $table->string('certificate_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('certificate_path')->nullable();
            $table->string('certificate_name')->nullable();
            // pending (sent by the employee), verified or rejected.
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['employee_id', 'title']);
        });

        // Never deleted. Free text is encrypted with the application key.
        Schema::create('employee_cases', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->index();
            // The person the disciplinary case is about, or who raised the grievance.
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            // For a grievance: the person it is about, if any.
            $table->foreignId('respondent_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('status', 30)->index();
            $table->text('title');
            $table->text('details');
            $table->date('incident_on')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at')->nullable();
            // What the employee is told; they see the case from this point.
            $table->text('notice_text')->nullable();
            $table->timestamp('notice_issued_at')->nullable();
            $table->date('response_due_on')->nullable();
            $table->dateTime('hearing_at')->nullable();
            $table->string('hearing_location', 200)->nullable();
            $table->string('outcome', 30)->nullable();
            $table->text('outcome_text')->nullable();
            $table->date('warning_expires_on')->nullable()->index();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('appeal_text')->nullable();
            $table->timestamp('appealed_at')->nullable();
            $table->string('appeal_outcome', 20)->nullable();
            $table->text('appeal_outcome_text')->nullable();
            $table->timestamp('appeal_decided_at')->nullable();
            $table->foreignId('appeal_decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('close_reason')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // The case history. Rows are only ever added.
        Schema::create('case_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_case_id')->constrained()->restrictOnDelete();
            // note, response, status
            $table->string('kind', 20);
            $table->text('body')->nullable();
            $table->boolean('visible_to_employee')->default(false);
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_entries');
        Schema::dropIfExists('employee_cases');
        Schema::dropIfExists('training_records');
    }
};
