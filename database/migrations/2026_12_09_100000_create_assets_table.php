<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The company's property. Who holds an item is kept in employee_equipment, one row per issue.
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('tag', 30)->unique();
            $table->string('name', 150);
            $table->string('category', 20)->index();
            $table->string('make', 100)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('serial_number', 100)->nullable()->index();
            $table->date('purchased_on')->nullable();
            $table->decimal('purchase_cost', 12, 2)->nullable();
            $table->string('supplier', 150)->nullable();
            $table->date('warranty_expires_on')->nullable()->index();
            $table->string('location', 150)->nullable();
            $table->string('condition', 10)->default('good');
            // available, assigned, in_repair, retired or lost.
            $table->string('status', 15)->default('available')->index();
            $table->text('notes')->nullable();
            $table->date('retired_on')->nullable();
            $table->string('retire_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('employee_equipment', function (Blueprint $table) {
            $table->foreignId('asset_id')->nullable()->after('employee_id')->constrained('assets')->restrictOnDelete();
            $table->string('condition_out', 10)->nullable();
            $table->string('condition_in', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employee_equipment', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asset_id');
            $table->dropColumn(['condition_out', 'condition_in']);
        });
        Schema::dropIfExists('assets');
    }
};
