<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value');
            $table->timestamps();
        });

        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('code', 20)->unique();
            $table->string('description', 500)->nullable();
            $table->boolean('is_paid')->default(true);
            $table->boolean('requires_attachment')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('leave_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_type_id')->constrained()->restrictOnDelete();
            // Null means the rule applies to everyone.
            $table->string('employment_type', 30)->nullable();
            $table->string('gender', 30)->nullable();
            // Null means no balance limit.
            $table->decimal('days_per_year', 5, 2)->nullable();
            $table->string('accrual_method', 20)->default('upfront');
            $table->boolean('prorate_first_year')->default(false);
            $table->decimal('carry_over_max', 5, 2)->default(0);
            $table->unsignedSmallInteger('min_service_months')->default(0);
            $table->unsignedSmallInteger('min_notice_days')->default(0);
            $table->unsignedSmallInteger('max_consecutive_days')->nullable();
            $table->boolean('counts_non_working_days')->default(false);
            $table->boolean('counts_holidays')->default(false);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();

            $table->index(['leave_type_id', 'effective_from']);
        });

        Schema::create('leave_policy_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_policy_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->string('approver_type', 30);

            $table->unique(['leave_policy_id', 'sequence']);
        });

        Schema::create('leave_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('leave_year');
            $table->decimal('entitled', 6, 2)->default(0);
            $table->decimal('carried_over', 6, 2)->default(0);
            $table->decimal('adjusted', 6, 2)->default(0);
            $table->decimal('used', 6, 2)->default(0);
            $table->decimal('pending', 6, 2)->default(0);
            $table->boolean('is_limited')->default(true);
            // Set once the previous year's remainder has been considered.
            $table->timestamp('carry_over_processed_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'leave_type_id', 'leave_year']);
        });

        Schema::create('leave_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('leave_policy_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('days', 6, 2)->default(0);
            $table->string('reason', 1000)->nullable();
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedTinyInteger('current_step')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'start_date', 'end_date']);
        });

        Schema::create('leave_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_application_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->string('approver_type', 30);
            $table->string('decision', 20)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            // assigned, substitute or override
            $table->string('acted_as', 20)->nullable();
            $table->string('comment', 1000)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['leave_application_id', 'sequence']);
        });

        Schema::create('leave_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_balance_id')->constrained()->restrictOnDelete();
            $table->foreignId('leave_application_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->decimal('days', 6, 2);
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['leave_balance_id', 'id']);
        });

        Schema::create('public_holidays', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->date('date')->unique();
            // Repeats on the same day and month every year.
            $table->boolean('is_recurring')->default(false);
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('notification_id');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('channel', 20);
            $table->string('status', 20)->default('queued')->index();
            $table->string('error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['notification_id', 'channel']);
        });
    }

    public function down(): void
    {
        foreach (['notification_deliveries', 'notifications', 'public_holidays', 'leave_transactions',
            'leave_approvals', 'leave_applications', 'leave_balances', 'leave_policy_steps',
            'leave_policies', 'leave_types', 'system_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
