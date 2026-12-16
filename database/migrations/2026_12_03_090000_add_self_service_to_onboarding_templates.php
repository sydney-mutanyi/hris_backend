<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_templates', function (Blueprint $table) {
            // Whether employees may start this checklist for themselves.
            $table->boolean('is_self_service')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_templates', function (Blueprint $table) {
            $table->dropColumn('is_self_service');
        });
    }
};
