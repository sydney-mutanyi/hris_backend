<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Quoted in contracts. Encrypted by the application, hence text.
        Schema::table('employees', function (Blueprint $table) {
            $table->text('national_id_number')->nullable()->after('residential_address');
            $table->text('kra_pin')->nullable()->after('national_id_number');
        });

        Schema::create('contract_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            // Null when the template suits any type of contract.
            $table->string('contract_type', 30)->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('contract_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_template_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->mediumText('body');
            // draft, submitted, approved or superseded
            $table->string('status', 20)->default('draft')->index();
            // Everyone who wrote or sent in this text; none of them may approve it.
            $table->json('author_ids');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('review_comment', 1000)->nullable();
            $table->timestamps();

            $table->unique(['contract_template_id', 'version'], 'template_version_unique');
        });

        Schema::create('contract_wordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_contract_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('contract_template_version_id')->constrained()->restrictOnDelete();
            // preparing, awaiting_approval, returned, approved or issued
            $table->string('status', 20)->default('preparing')->index();
            // Encrypted by the application: pay and personal numbers.
            $table->text('salary')->nullable();
            $table->mediumText('additional_terms')->nullable();
            $table->longText('content')->nullable();
            $table->text('signature')->nullable();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('review_comment', 1000)->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_wordings');
        Schema::dropIfExists('contract_template_versions');
        Schema::dropIfExists('contract_templates');
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['national_id_number', 'kra_pin']));
    }
};
