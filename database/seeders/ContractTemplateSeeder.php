<?php

namespace Database\Seeders;

use App\Models\ContractTemplate;
use App\Models\ContractTemplateVersion;
use Illuminate\Database\Seeder;

/**
 * A ready-to-use, approved fixed term contract template. An older database
 * that still holds the earlier sample draft has it replaced with this wording.
 */
class ContractTemplateSeeder extends Seeder
{
    private const NAME = 'Fixed term contract';

    private const OLD_SAMPLE_NAME = 'Sample: fixed term contract';

    public function run(): void
    {
        $old = ContractTemplate::query()->where('name', self::OLD_SAMPLE_NAME)->first();

        if ($old !== null) {
            $version = $old->versions()->orderByDesc('version')->first();
            if ($version !== null && str_contains($version->body, '[SAMPLE WORDING')) {
                $old->forceFill(['name' => self::NAME])->save();
                $version->forceFill(['body' => self::body()] + ($version->status === 'approved' ? [] : self::approved()))->save();
            }

            return;
        }

        if (ContractTemplate::query()->exists()) {
            return;
        }

        $template = ContractTemplate::create(['name' => self::NAME, 'contract_type' => 'contract']);
        $version = new ContractTemplateVersion(['body' => self::body()]);
        $version->forceFill([
            'contract_template_id' => $template->id, 'version' => 1, 'author_ids' => [],
        ] + self::approved())->save();
    }

    /** @return array<string, mixed> */
    private static function approved(): array
    {
        return ['status' => 'approved', 'submitted_at' => now(), 'approved_at' => now()];
    }

    private static function body(): string
    {
        return <<<'TEXT'
        # Fixed term employment contract

        Reference {{contract_reference}}, issued on {{issue_date}}.

        This contract is between **{{employer_name}}** of {{employer_postal_address}} and **{{employee_name}}**, national ID or passport number {{national_id}}, KRA PIN {{kra_pin}}.

        ## Position

        1. You are employed as {{designation}} in the {{department}} department.
        2. Your place of work is {{work_location}}.

        ## Term

        1. This contract runs from {{start_date}} to {{end_date}}.
        2. Either party may end it by giving {{notice_period}} written notice.

        ## Pay

        1. Your salary is {{salary}}, paid monthly less statutory deductions.

        ## Other terms

        1. Working hours, leave and other benefits follow the employer's policies in force from time to time.
        2. You will keep the employer's confidential information private during and after your employment.
        3. Disputes will first be raised through the employer's grievance procedure.
        TEXT;
    }
}
