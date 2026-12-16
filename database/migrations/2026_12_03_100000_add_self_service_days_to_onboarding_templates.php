<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_templates', function (Blueprint $table) {
            // How long after joining an employee may start it themselves. Null means no limit.
            $table->unsignedSmallInteger('self_service_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_templates', function (Blueprint $table) {
            $table->dropColumn('self_service_days');
        });
    }
};
