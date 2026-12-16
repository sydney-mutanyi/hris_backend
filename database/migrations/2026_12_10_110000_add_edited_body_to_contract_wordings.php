<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // HR's own edit of the template text for one contract. Null means the template as approved.
        // Encrypted by the application, like the rest of what is typed for one person.
        Schema::table('contract_wordings', function (Blueprint $table) {
            $table->mediumText('body')->nullable()->after('contract_template_version_id');
        });
    }

    public function down(): void
    {
        Schema::table('contract_wordings', fn (Blueprint $table) => $table->dropColumn('body'));
    }
};
