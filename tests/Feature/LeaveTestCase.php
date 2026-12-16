<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeavePolicy;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An organisation with a department head, a supervisor, an HR officer and an
 * employee. Today is Monday 2 March 2026.
 */
abstract class LeaveTestCase extends TestCase
{
    protected LeaveType $annual;

    protected User $headUser;

    protected User $bossUser;

    protected User $workerUser;

    protected User $hrUser;

    protected Employee $head;

    protected Employee $boss;

    protected Employee $worker;

    protected Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-02 09:00:00');
        Storage::fake('local');

        $this->department = Department::factory()->create();
        [$this->headUser, $this->head] = $this->staff(RoleName::DepartmentHead);
        $this->department->update(['head_employee_id' => $this->head->id]);
        [$this->bossUser, $this->boss] = $this->staff(RoleName::Supervisor);
        [$this->workerUser, $this->worker] = $this->staff(RoleName::Employee, ['manager_id' => $this->boss->id]);
        $this->hrUser = $this->userWithRole(RoleName::HrOfficer);

        $this->annual = LeaveType::factory()->create(['name' => 'Annual leave']);
    }

    /** @return array{0: User, 1: Employee} */
    protected function staff(RoleName $role, array $attributes = []): array
    {
        $user = $this->userWithRole($role);
        $employee = Employee::factory()->create([
            'user_id' => $user->id, 'department_id' => $this->department->id, 'joined_on' => '2024-01-01', ...$attributes,
        ]);

        return [$user, $employee];
    }

    protected function policy(array $attributes = [], array $steps = ['supervisor', 'hr']): LeavePolicy
    {
        $policy = LeavePolicy::create([
            'leave_type_id' => $this->annual->id, 'days_per_year' => 20, 'effective_from' => '2024-01-01', ...$attributes,
        ]);

        foreach ($steps as $i => $type) {
            $policy->steps()->create(['sequence' => $i + 1, 'approver_type' => $type]);
        }

        return $policy;
    }

    /** Submits as the worker unless another user is given. */
    protected function apply(string $start, string $end, array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->workerUser)->post('/api/v1/leaves', [
            'leave_type_id' => $this->annual->id, 'start_date' => $start, 'end_date' => $end, 'submit' => '1', ...$extra,
        ], ['Accept' => 'application/json']);
    }

    protected function act(User $user, int $id, string $action, array $body = [])
    {
        return $this->actingAs($user)->postJson("/api/v1/leaves/{$id}/{$action}", $body);
    }

    protected function balance(?Employee $employee = null, int $year = 2026): LeaveBalance
    {
        return LeaveBalance::where([
            'employee_id' => ($employee ?? $this->worker)->id, 'leave_type_id' => $this->annual->id, 'leave_year' => $year,
        ])->firstOrFail();
    }

    /** Every column must equal the sum of its ledger entries. */
    protected function assertLedgerMatches(): void
    {
        foreach (LeaveBalance::with('transactions')->get() as $balance) {
            foreach (['entitled', 'carried_over', 'adjusted', 'used', 'pending'] as $column) {
                $sum = $balance->transactions->filter(fn ($t) => $t->type->column() === $column)->sum('days');
                $this->assertEqualsWithDelta($sum, $balance->{$column}, 0.001, "{$column} differs from the ledger");
            }
        }
    }

    protected function application(int $id): LeaveApplication
    {
        return LeaveApplication::findOrFail($id);
    }
}
