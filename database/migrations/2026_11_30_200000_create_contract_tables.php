<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('contract_type', 30);
            $table->date('start_date');
            // Null for an open-ended contract.
            $table->date('end_date')->nullable();
            $table->unsignedSmallInteger('notice_period_days')->nullable();
            // draft, upcoming, active, renewed or ended
            $table->string('status', 20)->default('draft')->index();
            $table->foreignId('previous_contract_id')->nullable()->unique()->constrained('employee_contracts')->restrictOnDelete();
            // The signed copy among the employee's documents.
            $table->foreignId('employee_document_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('notes', 2000)->nullable();

            $table->string('recommendation', 20)->nullable();
            $table->string('recommendation_comment', 1000)->nullable();
            $table->foreignId('recommended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('recommended_at')->nullable();

            $table->string('decision', 20)->nullable();
            $table->string('decision_comment', 1000)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();

            $table->date('ended_on')->nullable();
            $table->string('end_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
            $table->index(['status', 'end_date']);
        });

        Schema::create('contract_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_contract_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->string('comment', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        // Existing contract dates become each person's first record.
        $rows = DB::table('employees')->whereNotNull('contract_start_on')->whereNull('deleted_at')->get();

        foreach ($rows as $employee) {
            $current = in_array($employee->employment_status, ['active', 'suspended'], true);
            $id = DB::table('employee_contracts')->insertGetId([
                'employee_id' => $employee->id,
                'contract_type' => $employee->employment_type,
                'start_date' => $employee->contract_start_on,
                'end_date' => $employee->contract_end_on,
                'status' => $current ? 'active' : 'ended',
                'ended_on' => $current ? null : $employee->contract_end_on,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('contract_events')->insert([
                'employee_contract_id' => $id, 'event' => 'imported', 'comment' => 'Taken from the employee record',
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_events');
        Schema::dropIfExists('employee_contracts');
    }
};
