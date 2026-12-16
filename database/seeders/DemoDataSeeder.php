<?php

namespace Database\Seeders;

use App\Enums\RoleName;
use App\Enums\ReviewStage;
use App\Models\Announcement;
use App\Models\Candidate;
use App\Models\Contract;
use App\Models\Offboarding;
use App\Models\Onboarding;
use App\Models\Department;
use App\Models\Designation;
use App\Models\EmergencyContact;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Models\Equipment;
use App\Models\HrRequest;
use App\Models\JobApplication;
use App\Models\JobVacancy;
use App\Models\LeaveApplication;
use App\Models\LeavePolicy;
use App\Models\LeaveType;
use App\Models\OnboardingTemplate;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\PerformanceTarget;
use App\Models\ProfileChangeRequest;
use App\Models\PublicHoliday;
use App\Models\TrainingRecord;
use App\Models\User;
use App\Services\CaseService;
use App\Services\ContractService;
use App\Services\HrRequestService;
use App\Services\Leave\BalanceService;
use App\Services\Leave\LeaveService;
use App\Services\OffboardingService;
use App\Services\OnboardingService;
use App\Services\Performance\CycleService;
use App\Services\Performance\ReviewService;
use App\Services\ProfileChangeService;
use App\Services\RecruitmentService;
use App\Services\TrainingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Demonstration data for trying every part of the system by hand.
 *
 * Not part of DatabaseSeeder: run it on purpose with
 *   php artisan db:seed --class=DemoDataSeeder
 * In production it only runs when DEMO_PASSWORD is set, and the accounts get that
 * password instead of the published one. It can be run again; people and
 * accounts are matched by employee number or email, and each activity
 * (a leave request, a case, a vacancy) is skipped if it was seeded before.
 *
 * Everything goes through the same services the application uses, so
 * balances, approval steps and statuses are consistent.
 */
class DemoDataSeeder extends Seeder
{
    public const PASSWORD = 'Demo@12345';

    /** @var list<string> */
    private array $problems = [];

    private CarbonImmutable $today;

    /** @var array<string, Employee> */
    private array $staff = [];

    private User $hr;

    /** Enters leave on people's behalf; whoever entered a request can never be the one who decides it. */
    private User $admin;

    public function run(): void
    {
        if (app()->isProduction() && ! $this->safeForProduction($this->password())) {
            $this->command?->error('Demo data needs DEMO_PASSWORD in production: 12 or more characters, not the development password.');

            return;
        }

        $this->today = CarbonImmutable::today();

        $this->people();
        $this->holidays();
        $this->hr = User::where('email', 'hr@demo.test')->firstOrFail();
        $this->admin = User::where('email', 'admin@demo.test')->firstOrFail();

        foreach ([
            'equipment and emergency contacts' => fn () => $this->belongings(),
            'announcements' => fn () => $this->announcements(),
            'contracts' => fn () => $this->contracts(),
            'leave' => fn () => $this->leave(),
            'performance' => fn () => $this->performance(),
            'recruitment' => fn () => $this->recruitment(),
            'onboarding' => fn () => $this->onboarding(),
            'exits' => fn () => $this->exits(),
            'HR requests' => fn () => $this->requests(),
            'training' => fn () => $this->training(),
            'cases' => fn () => $this->cases(),
            'detail changes' => fn () => $this->detailChanges(),
        ] as $name => $section) {
            $this->attempt($name, $section);
        }

        // A server password stays out of deployment logs.
        $this->command?->info('Demo data is in place. Password for every @demo.test account: '
            .(app()->isProduction() ? 'the DEMO_PASSWORD value' : self::PASSWORD));

        foreach ($this->problems as $problem) {
            $this->command?->warn($problem);
        }
    }

    private function password(): string
    {
        return app()->isProduction() ? (string) config('hris.demo_password') : self::PASSWORD;
    }

    private function safeForProduction(string $password): bool
    {
        return mb_strlen($password) >= 12 && $password !== self::PASSWORD;
    }

    /** Runs one piece of seeding; a failure is reported, never fatal. */
    private function attempt(string $what, callable $do): mixed
    {
        try {
            return $do();
        } catch (Throwable $e) {
            $message = $e instanceof \Illuminate\Validation\ValidationException
                ? collect($e->errors())->flatten()->implode(' ')
                : $e->getMessage();
            $this->problems[] = "Skipped {$what}: ".$message;

            return null;
        }
    }

    private function on(int|string $offsetOrDate): string
    {
        return is_int($offsetOrDate)
            ? $this->today->addDays($offsetOrDate)->toDateString()
            : $offsetOrDate;
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function emp(string $number): Employee
    {
        return $this->staff[$number] ?? Employee::where('employee_number', $number)->firstOrFail();
    }

    private function userOf(string $number): User
    {
        return $this->emp($number)->user ?? throw new \RuntimeException("{$number} has no account.");
    }

    // ------------------------------------------------------------------ people

    /**
     * The departments and first ten people the rest of the data builds on, so that an
     * empty system can be filled. Whatever is already there is left as it is.
     */
    private function foundation(): void
    {
        $departments = [];
        foreach (['HR' => 'Human Resources', 'FIN' => 'Finance', 'OPS' => 'Operations', 'IT' => 'Information Technology'] as $code => $name) {
            $departments[$code] = Department::firstOrCreate(['code' => $code], ['name' => $name]);
        }

        foreach ([
            'HR Manager' => 'HR', 'HR Officer' => 'HR', 'Finance Manager' => 'FIN', 'Accountant' => 'FIN',
            'Operations Manager' => 'OPS', 'Operations Officer' => 'OPS', 'IT Lead' => 'IT',
            'Software Developer' => 'IT', 'Support Technician' => 'IT',
        ] as $title => $code) {
            Designation::firstOrCreate(['title' => $title], ['department_id' => $departments[$code]->id]);
        }

        // number, first, last, dept, designation, type, manager, joined, gender, born
        $rows = [
            ['EMP-0001', 'Grace', 'Wambui', 'HR', 'HR Manager', 'permanent', null, '2021-02-01', 'female', '1984-03-17'],
            ['EMP-0002', 'Peter', 'Otieno', 'OPS', 'Operations Manager', 'permanent', null, '2020-06-15', 'male', '1982-10-05'],
            ['EMP-0003', 'Mary', 'Njeri', 'FIN', 'Finance Manager', 'permanent', null, '2019-09-02', 'female', '1981-07-28'],
            ['EMP-0004', 'James', 'Mutua', 'IT', 'IT Lead', 'permanent', null, '2022-01-10', 'male', '1986-12-11'],
            ['EMP-0005', 'Lucy', 'Achieng', 'HR', 'HR Officer', 'permanent', 'EMP-0001', '2023-03-06', 'female', '1993-05-23'],
            ['EMP-0006', 'Daniel', 'Mwenda', 'OPS', 'Operations Officer', 'permanent', 'EMP-0002', '2023-07-03', 'male', '1998-12-03'],
            ['EMP-0007', 'Kevin', 'Kiprono', 'OPS', 'Operations Officer', 'contract', 'EMP-0002', '2025-04-01', 'male', '1995-02-14'],
            ['EMP-0008', 'Faith', 'Chebet', 'FIN', 'Accountant', 'permanent', 'EMP-0003', '2024-08-19', 'female', '1992-09-09'],
            ['EMP-0009', 'Brian', 'Kamau', 'IT', 'Software Developer', 'permanent', 'EMP-0004', '2026-09-01', 'male', '1994-04-02'],
            ['EMP-0010', 'Aisha', 'Hassan', 'IT', 'Support Technician', 'intern', 'EMP-0009', '2026-06-01', 'female', '2002-08-30'],
        ];

        foreach ($rows as [$number, $first, $last, $code, $title, $type, $manager, $joined, $gender, $born]) {
            $employee = Employee::withTrashed()->firstOrNew(['employee_number' => $number]);

            if (! $employee->exists) {
                $employee->forceFill([
                    'first_name' => $first, 'last_name' => $last, 'department_id' => $departments[$code]->id,
                    'designation_id' => Designation::where('title', $title)->firstOrFail()->id,
                    'employment_type' => $type, 'joined_on' => $joined, 'gender' => $gender,
                    'date_of_birth' => $born, 'nationality' => 'Kenyan',
                    'manager_id' => $manager ? $this->emp($manager)->id : null,
                    'work_location' => 'Head office, Nairobi', 'probation_status' => 'confirmed',
                ])->save();
            }

            $this->staff[$number] = $employee;
        }

        foreach (['HR' => 'EMP-0001', 'FIN' => 'EMP-0003', 'OPS' => 'EMP-0002', 'IT' => 'EMP-0004'] as $code => $head) {
            if ($departments[$code]->wasRecentlyCreated) {
                $departments[$code]->update(['head_employee_id' => $this->emp($head)->id]);
            }
        }

        // Leave cannot be asked for without a policy. Only for a system that has none yet.
        if (! LeavePolicy::query()->exists()) {
            foreach ([
                ['ANNUAL', 21, ['department_head', 'hr']], ['SICK', 14, ['hr']],
                ['COMPASSIONATE', 5, ['hr']], ['UNPAID', null, ['hr']],
            ] as [$code, $days, $steps]) {
                $policy = LeavePolicy::create([
                    'leave_type_id' => LeaveType::where('code', $code)->firstOrFail()->id,
                    'days_per_year' => $days,
                    'effective_from' => $this->today->subYear()->startOfYear()->toDateString(),
                ]);

                foreach ($steps as $index => $approver) {
                    $policy->steps()->create(['sequence' => $index + 1, 'approver_type' => $approver]);
                }
            }
        }

        // Sign-ins nobody else in the list below creates.
        foreach ([
            ['hr', 'EMP-0005', RoleName::HrAdministrator],
            ['head', 'EMP-0002', RoleName::DepartmentHead],
            ['employee', 'EMP-0006', RoleName::Employee],
        ] as [$account, $number, $role]) {
            $employee = $this->emp($number);

            if ($employee->user_id === null && ! User::where('email', "{$account}@demo.test")->exists()) {
                $this->account("{$account}@demo.test", $employee->first_name.' '.$employee->last_name, $role, $employee);
            }
        }
    }

    private function people(): void
    {
        $this->foundation();

        $dept = fn (string $code) => Department::where('code', $code)->firstOrFail()->id;
        $role = fn (string $title) => Designation::where('title', $title)->firstOrFail()->id;

        // number, first, last, dept, designation, type, manager, joined, gender, born, account, role
        $rows = [
            ['EMP-0011', 'Njoki', 'Kariuki', 'HR', 'HR Officer', 'permanent', 'EMP-0001', '2024-03-04', 'female', '1993-04-12', 'hrofficer', RoleName::HrOfficer],
            ['EMP-0012', 'Daniel', 'Omondi', 'FIN', 'Accountant', 'permanent', 'EMP-0003', '2023-08-14', 'male', '1990-11-02', 'daniel', RoleName::Employee],
            ['EMP-0013', 'Wanjiru', 'Mwangi', 'FIN', 'Accountant', 'permanent', 'EMP-0003', '2025-02-03', 'female', '1996-07-21', 'wanjiru', RoleName::Employee],
            ['EMP-0014', 'Samuel', 'Kiptoo', 'OPS', 'Operations Officer', 'permanent', 'EMP-0002', '2022-05-09', 'male', '1988-01-30', 'samuel', RoleName::Employee],
            ['EMP-0015', 'Esther', 'Wafula', 'OPS', 'Operations Officer', 'contract', 'EMP-0002', '2026-02-02', 'female', '1994-09-15', 'esther', RoleName::Employee],
            ['EMP-0016', 'Collins', 'Otieno', 'OPS', 'Operations Officer', 'permanent', 'EMP-0002', '2026-11-02', 'male', '1997-03-08', 'collins', RoleName::Employee],
            ['EMP-0017', 'Mercy', 'Akinyi', 'IT', 'Software Developer', 'permanent', 'EMP-0009', '2024-06-17', 'female', '1995-12-05', 'mercy', RoleName::Employee],
            ['EMP-0018', 'Tony', 'Barasa', 'IT', 'Software Developer', 'permanent', 'EMP-0009', '2025-09-01', 'male', '1998-06-19', 'tony', RoleName::Employee],
            ['EMP-0019', 'Rose', 'Nyambura', 'IT', 'Support Technician', 'permanent', 'EMP-0009', '2023-11-20', 'female', '1991-02-26', 'rose', RoleName::Employee],
            ['EMP-0020', 'Hassan', 'Abdi', 'IT', 'Support Technician', 'casual', 'EMP-0009', '2026-06-01', 'male', '1999-10-10', 'hassan', RoleName::Employee],
            ['EMP-0021', 'Linet', 'Jepkoech', 'FIN', 'Accountant', 'part_time', 'EMP-0003', '2026-04-06', 'female', '1992-08-17', 'linet', RoleName::Employee],
            ['EMP-0022', 'Ibrahim', 'Salim', 'OPS', 'Operations Officer', 'permanent', 'EMP-0002', '2021-01-11', 'male', '1987-05-03', 'ibrahim', RoleName::Employee],
            ['EMP-0023', 'Beatrice', 'Naliaka', 'HR', 'HR Officer', 'contract', 'EMP-0001', '2026-09-01', 'female', '1998-01-22', 'beatrice', RoleName::Employee],
            ['EMP-0024', 'Patrick', 'Mutiso', 'IT', 'Software Developer', 'permanent', 'EMP-0009', '2026-11-16', 'male', '1996-04-29', 'patrick', RoleName::Employee],
            ['EMP-0025', 'Demo', 'Admin', 'IT', 'IT Lead', 'permanent', null, '2022-01-03', 'female', '1985-09-09', null, null],
        ];

        foreach ($rows as [$number, $first, $last, $d, $title, $type, $manager, $joined, $gender, $born, $account, $roleName]) {
            $employee = Employee::withTrashed()->firstOrNew(['employee_number' => $number]);
            $recent = $joined >= $this->today->subDays(90)->toDateString();
            $employee->forceFill([
                'first_name' => $first, 'last_name' => $last, 'department_id' => $dept($d),
                'designation_id' => $role($title), 'employment_type' => $type, 'joined_on' => $joined,
                'gender' => $gender, 'date_of_birth' => $born, 'nationality' => 'Kenyan',
                'personal_phone' => '+254 7'.random_int(10, 99).' '.random_int(100000, 999999),
                'personal_email' => strtolower($first).'.'.strtolower($last).'@example.com',
                'residential_address' => collect(['Kilimani, Nairobi', 'Westlands, Nairobi', 'Ruaka, Kiambu', 'Syokimau, Machakos', 'Nyali, Mombasa'])->random(),
                'work_location' => 'Head office, Nairobi',
                'probation_status' => $recent ? 'on_probation' : 'confirmed',
                'probation_end_on' => $recent ? CarbonImmutable::parse($joined)->addMonths(3)->toDateString() : null,
            ]);
            $employee->save();
            $this->staff[$number] = $employee;

            if ($account) {
                $this->account("{$account}@demo.test", "{$first} {$last}", $roleName, $employee);
            }
        }

        // Managers after everyone exists.
        foreach ($rows as [$number, , , , , , $manager]) {
            if ($manager) {
                $this->emp($number)->forceFill(['manager_id' => $this->emp($manager)->id])->save();
            }
        }

        // Existing people join the structure: supervisors, heads, and the aisle between them.
        $this->emp('EMP-0010')->forceFill(['manager_id' => $this->emp('EMP-0009')->id])->save();
        $this->emp('EMP-0007')->forceFill(['contract_start_on' => '2026-01-05', 'contract_end_on' => '2026-12-31'])->save();

        $this->account('supervisor@demo.test', 'Brian Kamau', RoleName::Supervisor, $this->emp('EMP-0009'));
        $this->account('finance@demo.test', 'Faith Chebet', RoleName::FinanceOfficer, $this->emp('EMP-0008'));
        $this->account('hrhead@demo.test', 'Grace Wambui', RoleName::DepartmentHead, $this->emp('EMP-0001'));
        $this->account('finhead@demo.test', 'Mary Njeri', RoleName::DepartmentHead, $this->emp('EMP-0003'));
        $this->account('ithead@demo.test', 'James Mutua', RoleName::DepartmentHead, $this->emp('EMP-0004'));
        $this->account('kevin@demo.test', 'Kevin Kiprono', RoleName::Employee, $this->emp('EMP-0007'));
        $this->account('aisha@demo.test', 'Aisha Hassan', RoleName::Employee, $this->emp('EMP-0010'));

        // Administrators are staff too: they get a record and their own leave.
        $admin = User::where('email', 'admin@demo.test')->first();

        if ($admin) {
            $this->emp('EMP-0025')->forceFill(['user_id' => $admin->id])->save();
        } elseif ($this->emp('EMP-0025')->user_id === null) {
            $this->account('admin@demo.test', 'Demo Admin', RoleName::SuperAdministrator, $this->emp('EMP-0025'));
        }

        foreach (['EMP-0001', 'EMP-0002', 'EMP-0003', 'EMP-0004'] as $number) {
            $this->emp($number)->refresh();
        }
    }

    private function account(string $email, string $name, RoleName $role, Employee $employee): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name' => $name, 'password' => $this->password(), 'is_active' => true,
            'password_set_at' => now(), 'temporary_password_expires_at' => null,
        ])->save();
        $user->syncRoles([$role->value]);
        $employee->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    private function holidays(): void
    {
        foreach ([
            ['2026-01-01', 'New Year\'s Day', true], ['2026-04-03', 'Good Friday', false], ['2026-04-06', 'Easter Monday', false],
            ['2026-05-01', 'Labour Day', true], ['2026-06-01', 'Madaraka Day', true], ['2026-10-10', 'Utamaduni Day', true],
            ['2026-10-20', 'Mashujaa Day', true], ['2027-01-01', 'New Year\'s Day', true], ['2027-03-26', 'Good Friday', false],
            ['2027-03-29', 'Easter Monday', false],
        ] as [$date, $name, $recurring]) {
            PublicHoliday::firstOrCreate(['date' => $date], ['name' => $name, 'is_recurring' => $recurring]);
        }
    }

    private function belongings(): void
    {
        $items = [
            ['EMP-0017', 'Laptop, Dell Latitude 5440', 'DL-8841', '2024-06-17'], ['EMP-0017', 'Security badge', 'B-2214', '2024-06-17'],
            ['EMP-0012', 'Laptop, HP EliteBook 840', 'HP-3392', '2023-08-14'], ['EMP-0014', 'Phone, Samsung A54', 'SM-6120', '2022-05-09'],
            ['EMP-0014', 'Safety boots and vest', null, '2022-05-09'], ['EMP-0022', 'Laptop, Lenovo ThinkPad E14', 'LN-7710', '2021-01-11'],
            ['EMP-0022', 'Office keys', 'K-018', '2021-01-11'], ['EMP-0022', 'Phone, Samsung A34', 'SM-5033', '2021-01-11'],
            ['EMP-0016', 'Laptop, Dell Latitude 3440', 'DL-9020', '2026-11-02'], ['EMP-0024', 'Laptop, Dell Latitude 5440', 'DL-9051', '2026-11-16'],
            ['EMP-0019', 'Toolkit and test devices', 'TK-040', '2023-11-20'],
        ];

        foreach ($items as [$number, $item, $serial, $assigned]) {
            Equipment::firstOrCreate(
                ['employee_id' => $this->emp($number)->id, 'item' => $item],
                ['serial_number' => $serial, 'assigned_on' => $assigned, 'assigned_by' => $this->hr->id],
            );
        }

        foreach (['EMP-0012', 'EMP-0013', 'EMP-0014', 'EMP-0016', 'EMP-0017', 'EMP-0022'] as $i => $number) {
            EmergencyContact::firstOrCreate(
                ['employee_id' => $this->emp($number)->id, 'priority' => 1],
                ['name' => ['Anne Wanjiku', 'Peter Mwangi', 'Lydia Achieng', 'Joseph Kamau', 'Grace Atieno', 'Amina Salim'][$i],
                    'relationship' => ['Spouse', 'Father', 'Sister', 'Spouse', 'Mother', 'Spouse'][$i],
                    'phone' => '+254 722 '.random_int(100000, 999999)],
            );
        }
    }

    private function announcements(): void
    {
        $it = Department::where('code', 'IT')->value('id');

        foreach ([
            ['Year-end office closure', 'The office closes on Friday 25 December and reopens on Monday 4 January. Please plan your leave early and hand over open work before you go.', null, $this->on(35)],
            ['Annual leave planning for 2027', 'Submit your 2027 leave plans to your supervisor by the end of January. Carried-over days must be used by 30 June.', null, $this->on(60)],
            ['Planned system maintenance', 'The IT team will take internal systems offline on Saturday between 22:00 and 02:00 for upgrades.', $it, $this->on(5)],
            ['Welcome to our newest colleagues', 'Please welcome Collins Otieno (Operations) and Patrick Mutiso (IT), who joined us in November.', null, $this->on(20)],
        ] as [$title, $body, $department, $expires]) {
            $announcement = Announcement::firstOrNew(['title' => $title]);
            $announcement->fill(['body' => $body, 'department_id' => $department, 'expires_on' => $expires]);
            $announcement->forceFill(['published_at' => now()->subDays(random_int(1, 6)), 'created_by' => $this->hr->id])->save();
        }
    }

    // --------------------------------------------------------------- contracts

    private function contracts(): void
    {
        $service = app(ContractService::class);

        // Fixed-term people get real contracts; everyone else is brought onto the system as open-ended.
        $terms = [
            ['EMP-0007', 'contract', '2026-01-05', '2026-12-31', 30],
            ['EMP-0015', 'contract', '2026-02-02', $this->on(55), 30],
            ['EMP-0023', 'contract', '2026-09-01', '2027-08-31', 30],
            ['EMP-0010', 'intern', '2026-08-03', $this->on(35), 14],
        ];

        foreach ($terms as [$number, $type, $start, $end, $notice]) {
            $employee = $this->emp($number);

            if (Contract::where('employee_id', $employee->id)->exists()) {
                continue;
            }

            $this->attempt("contract for {$number}", function () use ($service, $employee, $type, $start, $end, $notice) {
                $contract = $service->createDraft($this->hr, $employee, [
                    'contract_type' => $type, 'start_date' => $start, 'end_date' => $end, 'notice_period_days' => $notice,
                    'notes' => 'Seeded demonstration contract.',
                ]);
                $service->activate($this->hr, $contract);
            });
        }

        $this->attempt('contract recommendation', function () use ($service) {
            $contract = Contract::where('employee_id', $this->emp('EMP-0007')->id)->where('status', '!=', 'draft')->latest('id')->first();

            if ($contract && $contract->recommendation === null) {
                $service->recommend($this->userOf('EMP-0002'), $contract, 'renew', 'Kevin has been dependable all year. I recommend renewing for another twelve months.');
            }
        });
    }

    // ------------------------------------------------------------------- leave

    private function leave(): void
    {
        $balances = app(BalanceService::class);

        foreach (Employee::with('department')->get() as $employee) {
            foreach ([$this->today->year] as $year) {
                $this->attempt("leave balance for {$employee->employee_number}", fn () => $balances->syncAll($employee, $year));
            }
        }

        $annual = LeaveType::where('code', 'ANNUAL')->value('id');
        $sick = LeaveType::where('code', 'SICK')->value('id');
        $unpaid = LeaveType::where('code', 'UNPAID')->value('id');
        $compassionate = LeaveType::where('code', 'COMPASSIONATE')->value('id');

        // number, type, from, to, reason, outcome
        $plan = [
            ['EMP-0012', $annual, '2026-08-10', '2026-08-14', 'Family holiday in Diani', 'approved'],
            ['EMP-0017', $sick, '2026-11-19', '2026-11-20', 'Flu, seen by a doctor', 'approved'],
            ['EMP-0014', $annual, '2026-07-06', '2026-07-17', 'Two weeks away with family', 'approved'],
            ['EMP-0019', $annual, '2026-09-21', '2026-09-25', 'Rest', 'approved'],
            ['EMP-0013', $annual, '2026-10-12', '2026-10-16', 'Moving house', 'approved'],
            ['EMP-0011', $annual, $this->on(5), $this->on(9), 'Short break before the holidays', 'approved'],
            ['EMP-0017', $annual, '2026-12-28', '2026-12-31', 'Year-end with family upcountry', 'approved'],
            ['EMP-0007', $annual, '2027-01-11', '2027-01-15', 'Wedding travel', 'under_review'],
            ['EMP-0015', $annual, '2026-12-22', '2026-12-23', 'Travelling for Christmas', 'pending'],
            ['EMP-0018', $annual, '2027-01-04', '2027-01-08', 'Extended new year break', 'pending'],
            ['EMP-0021', $sick, $this->on(1), $this->on(2), 'Dental procedure', 'pending'],
            ['EMP-0019', $annual, $this->on(8), $this->on(12), 'Family event', 'rejected'],
            ['EMP-0014', $annual, '2026-12-01', '2026-12-03', 'Personal errands', 'cancelled'],
            ['EMP-0013', $annual, '2027-02-01', '2027-02-05', 'Not decided yet', 'draft'],
            ['EMP-0016', $compassionate, '2026-11-24', '2026-11-26', 'Bereavement in the family', 'approved'],
            ['EMP-0020', $unpaid, '2026-12-14', '2026-12-18', 'Personal matters', 'pending'],
            ['EMP-0005', $annual, $this->on(14), $this->on(18), 'Rest before year-end', 'pending'],
            ['EMP-0006', $annual, '2026-12-30', '2026-12-31', 'Year-end', 'draft'],
        ];

        foreach ($plan as [$number, $type, $from, $to, $reason, $outcome]) {
            if (LeaveApplication::where('employee_id', $this->emp($number)->id)->where('reason', "[demo] {$reason}")->exists()) {
                continue;
            }

            $this->attempt("leave for {$number} ({$outcome})", fn () => $this->leaveRequest($this->emp($number), $type, $from, $to, "[demo] {$reason}", $outcome));
        }
    }

    private function leaveRequest(Employee $employee, int $type, string $from, string $to, string $reason, string $outcome): void
    {
        $service = app(LeaveService::class);
        $application = $service->saveDraft($this->admin, $employee, new LeaveApplication, [
            'leave_type_id' => $type, 'start_date' => $from, 'end_date' => $to, 'reason' => $reason,
            'starts_midday' => false, 'ends_midday' => false,
        ], null);

        if ($outcome === 'draft') {
            return;
        }

        $application = $service->submit($this->admin, $application);

        match ($outcome) {
            'approved' => $this->approveAll($application),
            'under_review' => $this->approveSteps($application, 1),
            'rejected' => $service->reject($this->approverFor($application), $application->fresh(), 'We are short-staffed those days. Please choose other dates.'),
            'cancelled' => $service->cancel($employee->user ?? $this->admin, $application->fresh(), 'Plans changed'),
            default => null,
        };
    }

    private function approveAll(LeaveApplication $application): void
    {
        $this->approveSteps($application, 10);
    }

    private function approveSteps(LeaveApplication $application, int $steps): void
    {
        $service = app(LeaveService::class);

        for ($i = 0; $i < $steps; $i++) {
            $application = $application->fresh();

            if (! in_array($application->status->value, ['pending', 'under_review'], true)) {
                return;
            }

            $service->approve($this->approverFor($application), $application, 'Approved.');
        }
    }

    /** Who holds the current step: the manager, the department head, or HR. */
    private function approverFor(LeaveApplication $application): User
    {
        $application = $application->fresh(['employee.department', 'approvals']);
        $step = $application->approvals->firstWhere('sequence', $application->current_step);
        $employee = $application->employee;

        $candidate = match ($step?->approver_type->value) {
            'supervisor' => $employee->manager?->user,
            'department_head' => Employee::find($employee->department->head_employee_id)?->user,
            default => $this->hr,
        };

        // Nobody may decide their own request: HR's own manager and heads fall back to HR's administrator.
        if (! $candidate || $candidate->id === $employee->user_id) {
            $candidate = $this->hr;
        }

        return $candidate;
    }

    // ------------------------------------------------------------- performance

    private function performance(): void
    {
        $cycles = app(CycleService::class);
        $reviews = app(ReviewService::class);

        if (PerformanceCycle::where('name', '2026 annual performance review')->exists()) {
            return;
        }

        $cycle = $cycles->save($this->hr, null, [
            'name' => '2026 annual performance review', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'due_on' => $this->on(40),
        ]);

        $it = Department::where('code', 'IT')->value('id');
        $targets = [];

        foreach ([
            [$it, 'Ship the employee portal release', 'The portal goes live with leave, requests and records.', 'Release signed off by the end of Q4'],
            [$it, 'Keep internal systems available', 'Dependable systems for every department.', 'Uptime of 99.5% or better'],
        ] as [$department, $title, $description, $measure]) {
            $targets[] = PerformanceTarget::create([
                'performance_cycle_id' => $cycle->id, 'department_id' => $department, 'title' => $title,
                'description' => $description, 'measure' => $measure, 'created_by' => $this->hr->id,
            ]);
        }

        $cycles->open($this->hr, $cycle, []);

        $review = fn (string $number) => PerformanceReview::where('performance_cycle_id', $cycle->id)
            ->where('employee_id', $this->emp($number)->id)->first();

        $objectives = fn (array $rows) => $rows;
        $plan = fn (?PerformanceTarget $target = null) => $objectives([
            ['kind' => 'objective', 'title' => 'Deliver the main project on time', 'description' => 'Agree scope and deliver it.', 'measure' => 'Delivered by the agreed date', 'weight' => 50, 'performance_target_id' => $target?->id],
            ['kind' => 'kpi', 'title' => 'Quality of work', 'description' => 'Work that needs little rework.', 'measure' => 'Fewer than 3 reworks a quarter', 'weight' => 30],
            ['kind' => 'objective', 'title' => 'Learning and development', 'description' => 'Complete one relevant course.', 'measure' => 'Certificate on file', 'weight' => 20],
        ]);

        $rate = fn (PerformanceReview $r, array $levels) => ['items' => $r->objectives()->orderBy('position')->get()
            ->map(fn ($o, $i) => ['id' => $o->id, 'rating' => $levels[$i] ?? 3, 'comment' => 'Good progress.'])->all()];

        // Planning: some have objectives drafted, most are still empty.
        foreach (['EMP-0012', 'EMP-0013', 'EMP-0014'] as $number) {
            $this->attempt("objectives for {$number}", fn () => $reviews->saveObjectives($this->hr, $review($number), $plan()));
        }

        // Self stage: objectives agreed and released.
        foreach (['EMP-0019', 'EMP-0018'] as $number) {
            $this->attempt("released review for {$number}", function () use ($reviews, $review, $number, $plan, $targets) {
                $r = $review($number);
                $reviews->saveObjectives($this->hr, $r, $plan($targets[0]));
                $reviews->release($this->hr, $r->fresh());
            });
        }

        // Supervisor stage: the employee has finished their self-assessment.
        $this->attempt('review waiting on a supervisor', function () use ($reviews, $review, $plan, $rate, $targets) {
            $r = $review('EMP-0012');
            $reviews->release($this->hr, $r->fresh());
            $r = $r->fresh();
            $reviews->assess($this->userOf('EMP-0012'), $r, ReviewStage::Self, [...$rate($r, [4, 3, 3]), 'summary' => 'A steady year; I closed the books on time every month.'], true);
        });

        // Completed: every stage done.
        $this->attempt('a completed review', function () use ($reviews, $review, $plan, $rate, $targets) {
            $r = $review('EMP-0017');
            $reviews->saveObjectives($this->hr, $r, $plan($targets[0]));
            $reviews->release($this->hr, $r->fresh());
            $reviews->assess($this->userOf('EMP-0017'), $r->fresh(), ReviewStage::Self, [...$rate($r->fresh(), [4, 4, 3]), 'summary' => 'I delivered the portal modules and mentored a new developer.'], true);
            $reviews->assess($this->userOf('EMP-0009'), $r->fresh(), ReviewStage::Supervisor, [...$rate($r->fresh(), [4, 4, 3]), 'summary' => 'Strong delivery and reliable quality. Ready for more responsibility.'], true);
            $reviews->assess($this->userOf('EMP-0004'), $r->fresh(), ReviewStage::Head, ['summary' => 'I agree with the supervisor. A valued member of the team.'], true);
            $reviews->assess($this->hr, $r->fresh(), ReviewStage::Hr, ['summary' => 'Recommended for the 2027 development programme.'], true);
        });

        // A second cycle that has not started.
        $cycles->save($this->hr, null, [
            'name' => '2027 mid-year review', 'starts_on' => '2027-01-01', 'ends_on' => '2027-06-30', 'due_on' => '2027-07-31',
        ]);
    }

    // ------------------------------------------------------------- recruitment

    private function recruitment(): void
    {
        $service = app(RecruitmentService::class);

        $vacancy = function (string $title, string $dept, string $designation, int $positions, string $type, string $opens, string $closes, string $description, string $requirements, string $state) use ($service) {
            $vacancy = JobVacancy::firstOrNew(['title' => $title]);

            if ($vacancy->exists) {
                return null;
            }

            $vacancy->fill([
                'title' => $title, 'department_id' => Department::where('code', $dept)->value('id'),
                'designation_id' => Designation::where('title', $designation)->value('id'), 'description' => $description,
                'requirements' => $requirements, 'positions' => $positions, 'employment_type' => $type,
                'location' => 'Nairobi', 'opens_on' => $opens, 'closes_on' => $closes,
            ]);
            $vacancy->forceFill(['created_by' => $this->hr->id])->save();

            foreach (['draft' => [], 'published' => ['published'], 'applications_open' => ['published', 'applications_open'], 'closed' => ['published', 'applications_open', 'closed']][$state] as $next) {
                $service->setVacancyStatus($vacancy->fresh(), $next);
            }

            return $vacancy->fresh();
        };

        $apply = fn (JobVacancy $v, string $first, string $last, string $source, string $on) => $service->apply(
            $this->hr, $v, ['first_name' => $first, 'last_name' => $last, 'email' => strtolower("{$first}.{$last}@candidates.example.com"), 'phone' => '+254 7'.random_int(10, 99).' '.random_int(100000, 999999), 'source' => $source], $on,
        );

        $panel = [$this->user('finhead@demo.test')->id, $this->hr->id];

        $this->attempt('Senior Accountant vacancy', function () use ($vacancy, $apply, $service, $panel) {
            $v = $vacancy('Senior Accountant', 'FIN', 'Accountant', 1, 'permanent', $this->on(-24), $this->on(9), 'Lead month-end close, reconciliations and statutory returns.', 'CPA(K), five years in a similar role, strong Excel.', 'applications_open');

            if (! $v) {
                return;
            }

            $a = [];

            foreach ([['Grace', 'Mutheu', 'LinkedIn'], ['Victor', 'Cheruiyot', 'Referral'], ['Alice', 'Wekesa', 'Careers page'], ['Moses', 'Ndung\'u', 'BrighterMonday'], ['Faith', 'Anyango', 'LinkedIn'], ['Kelvin', 'Ouma', 'Careers page']] as $i => [$first, $last, $source]) {
                $a[] = $apply($v, $first, $last, $source, $this->on(-20 + $i * 2));
            }

            $service->move($this->hr, $a[0], 'under_review', null);
            $service->move($this->hr, $a[0], 'shortlisted', 'Strong technical background.');
            $service->move($this->hr, $a[1], 'under_review', null);
            $service->move($this->hr, $a[1], 'shortlisted', null);
            $service->move($this->hr, $a[2], 'under_review', null);
            $service->move($this->hr, $a[3], 'rejected', 'Does not meet the minimum experience.');
            $service->move($this->hr, $a[4], 'under_review', null);
            $service->schedule($this->hr, $a[0], ['scheduled_at' => $this->today->addDays(3)->setTime(10, 0)->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'Boardroom, 2nd floor'], $panel);
            $service->schedule($this->hr, $a[1], ['scheduled_at' => $this->today->addDays(4)->setTime(14, 0)->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'Microsoft Teams'], $panel);
        });

        $this->attempt('Support Technician vacancy', function () use ($vacancy, $apply, $service, $panel) {
            $v = $vacancy('Support Technician', 'IT', 'Support Technician', 2, 'permanent', $this->on(-70), $this->on(2), 'First-line support for staff devices and networks.', 'Diploma in IT, one year of support experience.', 'applications_open');

            if (! $v) {
                return;
            }

            $a = [];

            foreach ([['Kennedy', 'Maina'], ['Sharon', 'Chepkemoi'], ['Dennis', 'Oduor'], ['Joyce', 'Wairimu']] as $i => [$first, $last]) {
                $a[] = $apply($v, $first, $last, 'Careers page', $this->on(-65 + $i));
            }

            $service->move($this->hr, $a[0], 'under_review', null);
            $service->move($this->hr, $a[0], 'shortlisted', null);
            $service->move($this->hr, $a[0], 'selected', 'Best fit. Offer to be made.');
            $service->move($this->hr, $a[1], 'rejected', 'Another candidate was a better fit.');
            $service->move($this->hr, $a[2], 'rejected', null);
            $service->move($this->hr, $a[3], 'under_review', null);
            $v->forceFill(['status' => 'closed', 'closes_on' => $this->on(-40)])->save();
        });

        $this->attempt('Operations Officer vacancy', fn () => $vacancy('Operations Officer', 'OPS', 'Operations Officer', 2, 'contract', $this->on(7), $this->on(35), 'Coordinate daily field operations and reporting.', 'Degree in business or logistics.', 'published'));
        $this->attempt('HR Officer vacancy', fn () => $vacancy('HR Officer (draft)', 'HR', 'HR Officer', 1, 'permanent', $this->on(21), $this->on(50), 'Support the HR team with records, recruitment and payroll inputs.', 'Degree in HR; IHRM membership preferred.', 'draft'));
    }

    // -------------------------------------------------------- people movements

    private function onboarding(): void
    {
        $service = app(OnboardingService::class);
        $template = OnboardingTemplate::where('is_active', true)->value('id');

        foreach ([['EMP-0016', 'EMP-0016'], ['EMP-0024', 'EMP-0024']] as [$number]) {
            $employee = $this->emp($number);

            if (Onboarding::where('employee_id', $employee->id)->exists()) {
                continue;
            }

            $this->attempt("onboarding for {$number}", function () use ($service, $employee, $template, $number) {
                $onboarding = $service->start($this->hr, $employee, [$template], $employee->joined_on->toDateString());

                // The first starter is part-way through; the second has only just begun.
                if ($number === 'EMP-0016') {
                    foreach ($onboarding->tasks()->orderBy('id')->limit(3)->get() as $task) {
                        $service->updateTask($this->hr, $task, 'completed', 'Done.');
                    }
                }
            });
        }
    }

    private function exits(): void
    {
        $service = app(OffboardingService::class);
        $employee = $this->emp('EMP-0022');

        if (Offboarding::where('employee_id', $employee->id)->exists()) {
            return;
        }

        $this->attempt('exit for Ibrahim Salim', function () use ($service, $employee) {
            $exit = $service->start($this->hr, $employee, [
                'exit_type' => 'resigned', 'notice_given_on' => $this->on(-14), 'last_working_day' => $this->on(17),
                'reason' => 'Accepted a role closer to home.',
            ]);

            foreach ($exit->tasks()->orderBy('id')->limit(2)->get() as $task) {
                $service->updateTask($this->hr, $task, 'completed', 'Handed over.');
            }
        });
    }

    private function requests(): void
    {
        if (HrRequest::where('subject', 'like', 'Employment letter%')->exists()) {
            return;
        }

        $service = app(HrRequestService::class);
        $rows = [
            ['EMP-0017', 'employment_letter', 'Employment letter for a visa application', 'I am travelling in February and the embassy needs a letter confirming my role and salary.', 'in_progress'],
            ['EMP-0012', 'employment_confirmation', 'Employment confirmation for a bank loan', 'Please confirm my employment to Equity Bank. Reference attached to the loan form.', 'resolved'],
            ['EMP-0019', 'information_update', 'Change of next of kin', 'My next of kin has changed. Please tell me what documents you need.', 'open'],
            ['EMP-0014', 'assistance', 'Medical cover for my dependants', 'I would like to add my two children to my medical cover. What is the process?', 'open'],
            ['EMP-0013', 'enquiry', 'Question about my leave balance', 'My leave balance looks lower than I expected after the October leave.', 'resolved'],
            ['EMP-0018', 'assistance', 'Laptop replacement', 'The battery no longer holds a charge. Can IT and HR arrange a replacement?', 'rejected'],
        ];

        foreach ($rows as [$number, $type, $subject, $details, $status]) {
            $this->attempt("request: {$subject}", function () use ($service, $number, $type, $subject, $details, $status) {
                $request = $service->submit($this->emp($number), ['type' => $type, 'subject' => $subject, 'details' => $details], null);

                if ($status !== 'open') {
                    $service->setStatus($this->hr, $request, $status === 'resolved' ? 'in_progress' : $status);
                }

                if ($status === 'resolved') {
                    $service->comment($this->hr, $request->fresh(), 'Done. The letter has been sent to your work email.', false, true);
                    $service->setStatus($this->hr, $request->fresh(), 'resolved');
                } elseif ($status === 'in_progress') {
                    $service->comment($this->hr, $request->fresh(), 'We are preparing this. It will be ready in two working days.', false, true);
                } elseif ($status === 'rejected') {
                    $service->comment($this->hr, $request->fresh(), 'Replacements go through IT asset review first. Please raise it with IT support.', false, true);
                }
            });
        }
    }

    private function training(): void
    {
        if (TrainingRecord::where('title', 'First aid certification')->exists()) {
            return;
        }

        $service = app(TrainingService::class);
        $rows = [
            // number, as employee?, title, provider, kind, completed, expires, review
            ['EMP-0014', false, 'First aid certification', 'Kenya Red Cross', 'certification', '2024-12-20', $this->on(21), null],
            ['EMP-0012', false, 'IFRS update workshop', 'ICPAK', 'workshop', '2026-06-18', null, null],
            ['EMP-0015', false, 'Fire safety awareness', 'Safety First Ltd', 'course', '2025-10-01', $this->on(-70), null],
            ['EMP-0017', true, 'AWS Cloud Practitioner', 'Amazon Web Services', 'certification', '2026-09-12', '2029-09-12', 'pending'],
            ['EMP-0019', true, 'Customer service essentials', 'Online academy', 'course', '2026-08-30', null, 'rejected'],
            ['EMP-0018', true, 'Secure coding in practice', 'OWASP Kenya chapter', 'workshop', '2026-10-24', null, 'verified'],
            ['EMP-0011', false, 'Kenya Employment Law update', 'FKE', 'course', '2026-05-12', null, null],
        ];

        foreach ($rows as [$number, $self, $title, $provider, $kind, $completed, $expires, $review]) {
            $this->attempt("training: {$title}", function () use ($service, $number, $self, $title, $provider, $kind, $completed, $expires, $review) {
                $employee = $this->emp($number);
                $record = $service->create($self ? $employee->user : $this->hr, $employee, [
                    'title' => $title, 'provider' => $provider, 'kind' => $kind, 'completed_on' => $completed,
                    'expires_on' => $expires, 'notes' => null,
                ], null);

                if ($review === 'verified') {
                    $service->review($this->hr, $record, true, null);
                } elseif ($review === 'rejected') {
                    $service->review($this->hr, $record, false, 'The certificate is not attached. Please upload it and resubmit.');
                }
            });
        }
    }

    private function cases(): void
    {
        $service = app(CaseService::class);
        // Titles are stored encrypted, so they can only be compared once read back.
        $existing = EmployeeCase::all()->pluck('title');
        $fresh = fn (string $title) => ! $existing->contains($title);

        $fresh('Missed deployment handover') && $this->attempt('reported incident', fn () => $service->report($this->userOf('EMP-0009'), $this->emp('EMP-0018'), [
            'title' => 'Missed deployment handover', 'details' => 'Tony did not hand over a production change before leaving on Friday, which delayed Monday\'s release.',
            'incident_on' => $this->on(-3),
        ], null));

        $fresh('Repeated late arrival') && $this->attempt('disciplinary: notice issued', function () use ($service) {
            $case = $service->create($this->hr, 'disciplinary', $this->emp('EMP-0020'), null, [
                'title' => 'Repeated late arrival', 'details' => 'Late on nine working days in the last month, after a verbal reminder.', 'incident_on' => $this->on(-12),
            ]);
            $service->issueNotice($this->hr, $case->fresh(), 'You are asked to respond in writing to the attached record of lateness.', $this->on(5));
        });

        $fresh('Handling of petty cash') && $this->attempt('disciplinary: hearing scheduled', function () use ($service) {
            $case = $service->create($this->hr, 'disciplinary', $this->emp('EMP-0021'), null, [
                'title' => 'Handling of petty cash', 'details' => 'Petty cash for November does not reconcile; receipts for three entries are missing.', 'incident_on' => $this->on(-20),
            ]);
            $service->issueNotice($this->hr, $case->fresh(), 'You are invited to explain the missing receipts.', $this->on(2));
            $service->scheduleHearing($this->hr, $case->fresh(), $this->today->addDays(4)->setTime(14, 0)->toDateTimeString(), 'HR meeting room');
        });

        $fresh('Safety procedure not followed') && $this->attempt('disciplinary: decided', function () use ($service) {
            $case = $service->create($this->hr, 'disciplinary', $this->emp('EMP-0014'), null, [
                'title' => 'Safety procedure not followed', 'details' => 'Entered the loading bay without the required safety vest on two occasions.', 'incident_on' => $this->on(-60),
            ]);
            $service->issueNotice($this->hr, $case->fresh(), 'Please respond to the safety observation.', $this->on(1));
            $service->decide($this->hr, $case->fresh(), 'written_warning', 'A written warning is issued. Safety equipment must be worn at all times in the loading bay.', $this->on(300));
        });

        $fresh('Allocation of weekend support shifts') && $this->attempt('grievance: resolved', function () use ($service) {
            $case = $service->create($this->hr, 'grievance', $this->emp('EMP-0019'), $this->emp('EMP-0018'), [
                'title' => 'Allocation of weekend support shifts', 'details' => 'Weekend support shifts are not being shared fairly across the support team.', 'incident_on' => $this->on(-30),
            ]);
            $service->decide($this->hr, $case->fresh(), 'resolved_informally', 'A rota was agreed with the supervisor and shared with the team.', null);
            $service->close($this->hr, $case->fresh(), 'Resolved by agreement.');
        });
    }

    private function detailChanges(): void
    {
        if (ProfileChangeRequest::exists()) {
            return;
        }

        $service = app(ProfileChangeService::class);

        $this->attempt('pending detail change', fn () => $service->submit($this->userOf('EMP-0013'), $this->emp('EMP-0013'), [
            'personal' => ['personal_phone' => '+254 711 204 118', 'residential_address' => 'Kileleshwa, Nairobi'],
            'note' => 'I have moved house and changed my number.',
        ]));

        $this->attempt('second pending detail change', fn () => $service->submit($this->userOf('EMP-0017'), $this->emp('EMP-0017'), [
            'personal' => ['personal_email' => 'mercy.akinyi.new@example.com'],
            'note' => 'My old email address is closing.',
        ]));

        $this->attempt('approved detail change', function () use ($service) {
            $change = $service->submit($this->userOf('EMP-0012'), $this->emp('EMP-0012'), [
                'personal' => ['residential_address' => 'South B, Nairobi'], 'note' => 'New address.',
            ]);
            $service->approve($this->hr, $change, 'Updated.');
        });

        $this->attempt('rejected detail change', function () use ($service) {
            $change = $service->submit($this->userOf('EMP-0019'), $this->emp('EMP-0019'), [
                'personal' => ['nationality' => 'Ugandan'], 'note' => 'Please change my nationality.',
            ]);
            $service->reject($this->hr, $change, 'Nationality changes need a supporting document. Please send a copy of your passport to HR.');
        });
    }
}
