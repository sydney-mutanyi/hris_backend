<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Supports the audit log's date filter and the unread count polled by every client. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', fn (Blueprint $table) => $table->index('created_at'));
        Schema::table('notifications', fn (Blueprint $table) => $table
            ->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_unread_index'));
    }

    public function down(): void
    {
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropIndex(['created_at']));
        Schema::table('notifications', fn (Blueprint $table) => $table->dropIndex('notifications_unread_index'));
    }
};
