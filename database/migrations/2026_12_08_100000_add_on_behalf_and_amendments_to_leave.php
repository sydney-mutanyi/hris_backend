<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            // Set when HR entered the application for the employee.
            $table->foreignId('applied_by')->nullable()->constrained('users')->restrictOnDelete();
            // The latest change of dates by HR; every change is also in the audit log.
            $table->timestamp('amended_at')->nullable();
            $table->foreignId('amended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('amend_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('applied_by');
            $table->dropConstrainedForeignId('amended_by');
            $table->dropColumn(['amended_at', 'amend_reason']);
        });
    }
};
