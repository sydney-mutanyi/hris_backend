<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Staff without email sign in with their employee number.
            $table->string('email')->nullable()->change();
            // Set while the password was issued by someone else and must be replaced.
            $table->timestamp('temporary_password_expires_at')->nullable()->after('password_set_at');
        });
    }

    // The address stays optional: accounts without one may exist by now.
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('temporary_password_expires_at');
        });
    }
};
