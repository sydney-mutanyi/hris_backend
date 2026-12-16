<?php

namespace Database\Seeders;

use App\Models\OnboardingTemplate;
use Illuminate\Database\Seeder;

/** A starting checklist taken from the specification's example. Edit freely. */
class OnboardingTemplateSeeder extends Seeder
{
    public const DESCRIPTIONS = [
        'Collect employment documents' => 'Hand in your national ID or passport, KRA PIN, certificates and bank details so HR can complete your file.',
        'Complete employee details' => 'Fill in your date of birth, phone, address and an emergency contact.',
        'Acknowledge company policies' => 'Read the staff handbook, code of conduct and data protection policy, then confirm that you accept them.',
        'Create email account and system access' => 'Your work email and the system accounts you need are set up.',
        'Issue equipment' => 'You receive your laptop, access badge and any other work tools.',
        'Provide authorised administrative documents' => 'You receive the signed administrative documents you are entitled to.',
        'Confirm reporting supervisor' => 'Your department head confirms who you report to.',
        'Department orientation' => 'Your manager introduces the team, your role and how the department works.',
    ];

    public function run(): void
    {
        if (OnboardingTemplate::query()->exists()) {
            return;
        }

        $template = OnboardingTemplate::create(['name' => 'Standard onboarding']);

        foreach ([
            ['Collect employment documents', 'hr', 'document', 'hr', 0],
            ['Complete employee details', 'hr', 'profile', 'employee', 1],
            ['Acknowledge company policies', 'hr', 'acknowledgement', 'employee', 3],
            ['Create email account and system access', 'ict', 'general', 'hr', 0],
            ['Issue equipment', 'ict', 'equipment', 'hr', 0],
            ['Provide authorised administrative documents', 'finance', 'document', 'hr', 5],
            ['Confirm reporting supervisor', 'department', 'general', 'department_head', 0],
            ['Department orientation', 'department', 'orientation', 'manager', 5],
        ] as $position => [$title, $category, $type, $assignee, $due]) {
            $template->tasks()->create([
                'title' => $title, 'description' => self::DESCRIPTIONS[$title], 'category' => $category, 'type' => $type, 'assignee_type' => $assignee,
                'due_offset_days' => $due, 'position' => $position,
            ]);
        }
    }
}
