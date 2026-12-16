<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\TrainingRecord;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * HR's entries count as verified at once. What employees send in, and what HR
 * records for themselves, waits for someone else to verify it.
 */
class TrainingService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    /** Whether the user may record and review this person's training. */
    public function manages(User $user, Employee $employee): bool
    {
        return $user->can(PermissionName::TrainingManage->value) && ! $employee->isOwnedBy($user);
    }

    public function create(User $actor, Employee $employee, array $data, ?UploadedFile $file): TrainingRecord
    {
        return $this->withFile($employee, $file, function (?array $stored) use ($actor, $employee, $data) {
            $record = new TrainingRecord($data);
            $verified = $this->manages($actor, $employee);
            $record->forceFill([
                'employee_id' => $employee->id,
                'created_by' => $actor->id,
                'status' => $verified ? 'verified' : 'pending',
                'reviewed_by' => $verified ? $actor->id : null,
                'reviewed_at' => $verified ? now() : null,
                ...$this->file($stored),
            ])->save();
            $this->audit->record('training.recorded', $record, new: ['status' => $record->status], actor: $actor);

            if (! $verified) {
                $this->notifier->send($this->reviewers($employee), new AppNotification('training',
                    'Training record to verify', "{$employee->full_name} sent a training record for checking.",
                    "/employees/{$employee->reference()}?tab=training"));
            }

            return $record;
        });
    }

    /** HR edits any record but their own; the employee edits theirs until it is verified. */
    public function update(User $actor, TrainingRecord $record, array $data, ?UploadedFile $file): TrainingRecord
    {
        $employee = $record->employee;

        return $this->withFile($employee, $file, function (?array $stored) use ($actor, $record, $data, $employee) {
            $record = TrainingRecord::lockForUpdate()->findOrFail($record->id);
            $hr = $this->manages($actor, $employee);

            if (! $hr && $record->status === 'verified') {
                $this->fail('A verified record can only be changed by HR.');
            }

            $old = $record->certificate_path;
            $record->fill($data)->forceFill($this->file($stored));

            // A change by the employee goes back for checking.
            if (! $hr) {
                $record->forceFill(['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);
            }

            $record->save();
            $this->audit->record('training.updated', $record, new: ['status' => $record->status], actor: $actor);

            if ($stored && $old) {
                DB::afterCommit(fn () => PrivateFiles::delete($old));
            }

            return $record;
        });
    }

    public function review(User $actor, TrainingRecord $record, bool $verify, ?string $note): TrainingRecord
    {
        return DB::transaction(function () use ($actor, $record, $verify, $note) {
            $record = TrainingRecord::with('employee.user')->lockForUpdate()->findOrFail($record->id);

            if (! $this->manages($actor, $record->employee)) {
                abort(403);
            }

            if ($record->status !== 'pending') {
                $this->fail('Only a record waiting for checking can be verified or rejected.');
            }

            $record->forceFill([
                'status' => $verify ? 'verified' : 'rejected',
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note,
            ])->save();
            $this->audit->record($verify ? 'training.verified' : 'training.rejected', $record, actor: $actor);

            $this->notifier->send([$record->employee->user], new AppNotification('training',
                $verify ? 'Training record verified' : 'Training record not accepted',
                $verify ? "HR verified your record of {$record->title}."
                    : "HR did not accept your record of {$record->title}. Open it to read why.",
                '/my-record?tab=training'));

            return $record;
        });
    }

    public function delete(User $actor, TrainingRecord $record): void
    {
        DB::transaction(function () use ($actor, $record) {
            $record = TrainingRecord::lockForUpdate()->findOrFail($record->id);

            if (! $this->manages($actor, $record->employee) && $record->status === 'verified') {
                $this->fail('A verified record can only be removed by HR.');
            }

            // Kept, hidden, so the history and the file survive for the audit trail.
            $record->delete();
            $this->audit->record('training.removed', $record, actor: $actor);
        });
    }

    /** @return iterable<User> */
    private function reviewers(Employee $employee): iterable
    {
        return User::permission(PermissionName::TrainingManage->value)->where('is_active', true)->get()
            ->reject(fn (User $u) => $u->id === $employee->user_id);
    }

    private function file(?array $stored): array
    {
        return $stored ? ['certificate_path' => $stored['path'], 'certificate_name' => $stored['name']] : [];
    }

    private function withFile(Employee $employee, ?UploadedFile $file, callable $save): TrainingRecord
    {
        $stored = $file ? PrivateFiles::store($file, "training/{$employee->id}") : null;

        try {
            return DB::transaction(fn () => $save($stored));
        } catch (Throwable $e) {
            if ($stored) {
                PrivateFiles::delete($stored['path']);
            }

            throw $e;
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['record' => [$message]]);
    }
}
