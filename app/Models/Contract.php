<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use App\Enums\PermissionName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One term of employment. Status changes only through ContractService. */
class Contract extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'CON';

    /** What a person sees: stored status, refined by the end date. */
    public const STATES = ['draft', 'upcoming', 'active', 'expiring', 'overdue', 'renewed', 'ended', 'cancelled'];

    /** Never signed: still a draft, or dropped after it had been issued. */
    public const UNSIGNED = ['draft', 'cancelled'];

    public const CHOICES = ['renew', 'do_not_renew'];

    protected $table = 'employee_contracts';

    protected $fillable = [
        'contract_type', 'start_date', 'end_date', 'notice_period_days', 'employee_document_id', 'notes',
    ];

    protected $attributes = [
        'status' => 'draft', 'end_date' => null, 'notice_period_days' => null, 'previous_contract_id' => null,
        'employee_document_id' => null, 'notes' => null, 'recommendation' => null, 'recommendation_comment' => null,
        'recommended_by' => null, 'recommended_at' => null, 'decision' => null, 'decision_comment' => null,
        'decided_by' => null, 'decided_at' => null, 'ended_on' => null, 'end_reason' => null, 'created_by' => null,
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d',
            'notice_period_days' => 'integer', 'recommended_at' => 'datetime', 'decided_at' => 'datetime',
        ];
    }

    public function state(CarbonImmutable $today, int $windowDays): string
    {
        if ($this->status !== 'active' || $this->end_date === null) {
            return $this->status;
        }

        $end = $this->end_date->format('Y-m-d');

        return match (true) {
            $end < $today->toDateString() => 'overdue',
            $end <= $today->addDays($windowDays)->toDateString() => 'expiring',
            default => 'active',
        };
    }

    /** The same rules as state(), expressed for queries. */
    public function scopeInState(Builder $query, string $state, CarbonImmutable $today, int $windowDays): void
    {
        $from = $today->toDateString();
        $until = $today->addDays($windowDays)->toDateString();

        match ($state) {
            'overdue' => $query->where('status', 'active')->whereDate('end_date', '<', $from),
            'expiring' => $query->where('status', 'active')->whereDate('end_date', '>=', $from)
                ->whereDate('end_date', '<=', $until),
            'active' => $query->where('status', 'active')->where(fn (Builder $q) => $q
                ->whereNull('end_date')->orWhereDate('end_date', '>', $until)),
            default => $query->where('status', $state),
        };
    }

    /**
     * Everything for holders of contracts.view. Otherwise a person's own
     * contracts, and those in departments they head if they make
     * recommendations. Drafts are HR's working papers, except that people read
     * their own once its wording has been issued to them.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->can(PermissionName::ContractsView->value)) {
            return;
        }

        $own = $user->employee;
        $headed = [];

        if ($own && $own->employment_status->isCurrent() && $user->can(PermissionName::ContractsRecommend->value)) {
            $headed = Department::withDescendants(Department::where('head_employee_id', $own->id)->pluck('id')->all());
        }

        $query->where(fn (Builder $scope) => $scope
            ->where(fn (Builder $signed) => $signed->whereNotIn('status', self::UNSIGNED)
                ->whereHas('employee', fn (Builder $employees) => $employees
                    ->where(fn (Builder $q) => $q->where('user_id', $user->id)
                        ->when($headed !== [], fn (Builder $q) => $q->orWhereIn('department_id', $headed)))))
            ->orWhere(fn (Builder $issued) => $issued->where('status', 'draft')
                ->whereHas('wording', fn (Builder $wording) => $wording->where('status', 'issued'))
                ->whereHas('employee', fn (Builder $employee) => $employee->where('user_id', $user->id))));
    }

    /**
     * Whether this person is held to what the subject of a contract may do.
     * Normally nobody acts on their own; holders of contracts.override may.
     */
    public static function boundAsSubject(Employee $employee, User $user): bool
    {
        return $employee->isOwnedBy($user) && ! $user->can(PermissionName::ContractsOverride->value);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(EmployeeDocument::class, 'employee_document_id')->withTrashed();
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_contract_id');
    }

    public function renewal(): HasOne
    {
        return $this->hasOne(self::class, 'previous_contract_id');
    }

    public function wording(): HasOne
    {
        return $this->hasOne(ContractWording::class, 'employee_contract_id');
    }

    public function issuedCopies(): HasMany
    {
        return $this->hasMany(ContractIssuedCopy::class, 'employee_contract_id')->orderByDesc('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ContractEvent::class, 'employee_contract_id')->orderBy('id');
    }

    public function recommender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommended_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
