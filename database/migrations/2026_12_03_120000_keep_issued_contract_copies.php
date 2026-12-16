<?php

use App\Services\Branding;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every issue of a contract, kept for good. A contract with one cannot be deleted.
        Schema::create('contract_issued_copies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('contract_template_version_id')->constrained()->restrictOnDelete();
            // Encrypted by the application, as on the wording.
            $table->longText('content');
            $table->text('signature');
            // The logo as it was; null for the application's own.
            $table->string('logo_path')->nullable();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('issued_at');
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
        });

        Schema::table('contract_wordings', function (Blueprint $table) {
            // What the approver was shown.
            $table->string('approved_fingerprint', 64)->nullable()->after('approved_at');
        });

        $issued = DB::table('contract_wordings')->where('status', 'issued')->get();

        if ($issued->isNotEmpty()) {
            $logo = app(Branding::class)->keepLogoCopy('contract-logos');

            foreach ($issued as $wording) {
                DB::table('contract_issued_copies')->insert([
                    'employee_contract_id' => $wording->employee_contract_id,
                    'contract_template_version_id' => $wording->contract_template_version_id,
                    // Already encrypted with the same key, so copied as stored.
                    'content' => $wording->content, 'signature' => $wording->signature, 'logo_path' => $logo,
                    'issued_by' => $wording->issued_by, 'issued_at' => $wording->issued_at,
                ]);
            }
        }

        // Salaries now need a second person, and earlier approvals did not record what was seen.
        DB::table('contract_wordings')
            ->where(fn ($q) => $q->where('status', 'approved')
                ->orWhere(fn ($q) => $q->where('status', 'preparing')->whereNotNull('salary')))
            ->update(['status' => 'awaiting_approval', 'approved_by' => null, 'approved_at' => null]);
    }

    public function down(): void
    {
        Schema::table('contract_wordings', fn (Blueprint $table) => $table->dropColumn('approved_fingerprint'));
        Schema::dropIfExists('contract_issued_copies');
    }
};
