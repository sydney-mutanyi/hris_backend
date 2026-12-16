<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A person's way out: notice, handover, clearance and the exit interview.
        Schema::create('offboardings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            // The employment status the person takes on when the exit is completed.
            $table->string('exit_type', 30);
            $table->date('notice_given_on')->nullable();
            $table->date('last_working_day')->index();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('in_progress')->index();
            // Seen by HR only.
            $table->json('exit_interview')->nullable();
            $table->boolean('raised_by_employee')->default(false);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('offboarding_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offboarding_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('category', 40);
            // hr, manager, department_head or employee: worked out when asked.
            $table->string('assignee_type', 20);
            $table->foreignId('equipment_id')->nullable()->constrained('employee_equipment')->nullOnDelete();
            $table->date('due_on');
            $table->string('status', 20)->default('pending');
            $table->text('notes')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        // Changes an employee asks for to their own personal details, applied once HR agrees.
        Schema::create('profile_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->json('changes');
            $table->json('previous');
            $table->text('note')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_comment')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_change_requests');
        Schema::dropIfExists('offboarding_tasks');
        Schema::dropIfExists('offboardings');
    }
};
