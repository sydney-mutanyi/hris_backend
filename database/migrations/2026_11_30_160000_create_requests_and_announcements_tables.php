<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('type', 40);
            $table->string('subject', 200);
            $table->text('details');
            $table->string('status', 20)->default('open')->index();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            // The letter or file HR sends back.
            $table->string('response_path')->nullable();
            $table->string('response_name')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('hr_request_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hr_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('body');
            // Visible to HR only.
            $table->boolean('is_internal')->default(false);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('body');
            // Null means everyone.
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('published_at')->nullable()->index();
            $table->date('expires_on')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // One row per warning already given, so nothing is announced twice.
        Schema::create('expiry_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->date('expires_on');
            $table->unsignedSmallInteger('threshold_days');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['subject_type', 'subject_id', 'expires_on', 'threshold_days'], 'expiry_alerts_once');
        });
    }

    public function down(): void
    {
        foreach (['expiry_alerts', 'announcements', 'hr_request_comments', 'hr_requests'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
