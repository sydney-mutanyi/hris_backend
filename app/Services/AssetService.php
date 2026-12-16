<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\User;
use App\Notifications\AppNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The asset register: adding items, issuing them, taking them back and retiring them. */
class AssetService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    public function create(User $actor, array $data): Asset
    {
        return DB::transaction(function () use ($actor, $data) {
            $asset = new Asset($data);
            $asset->forceFill(['tag' => Asset::nextTag(), 'created_by' => $actor->id])->save();
            $this->audit->record('asset.created', $asset, new: ['tag' => $asset->tag, 'name' => $asset->name], actor: $actor);

            return $asset;
        });
    }

    public function update(User $actor, Asset $asset, array $data): Asset
    {
        return DB::transaction(function () use ($actor, $asset, $data) {
            $asset = Asset::lockForUpdate()->findOrFail($asset->id);
            $asset->fill($data);
            $changes = $asset->getDirty();
            $old = array_intersect_key($asset->getOriginal(), $changes);
            $asset->save();

            if ($changes) {
                $this->audit->record('asset.updated', $asset, old: $old, new: $changes, actor: $actor);
            }

            return $asset;
        });
    }

    /** Hand the item to an employee. HR cannot issue to themselves. */
    public function assign(User $actor, Asset $asset, Employee $employee, array $data): Asset
    {
        return DB::transaction(function () use ($actor, $asset, $employee, $data) {
            $asset = Asset::lockForUpdate()->findOrFail($asset->id);

            if ($asset->status !== 'available') {
                $this->fail('asset', $asset->status === 'assigned'
                    ? 'This item is already issued. Record its return first.'
                    : 'Only an available item can be issued.');
            }

            if ($employee->isOwnedBy($actor)) {
                $this->fail('employee_id', 'Someone else must issue company property to you.');
            }

            if (! $employee->employment_status->isCurrent()) {
                $this->fail('employee_id', 'This person is no longer employed.');
            }

            $issue = Equipment::create([
                'employee_id' => $employee->id,
                'asset_id' => $asset->id,
                'item' => $asset->name.' ('.$asset->tag.')',
                'serial_number' => $asset->serial_number,
                'notes' => $data['notes'] ?? null,
                'assigned_on' => $data['assigned_on'],
                'assigned_by' => $actor->id,
                'condition_out' => $asset->condition,
            ]);
            $asset->forceFill(['status' => 'assigned'])->save();
            $this->audit->record('asset.issued', $asset, new: [
                'employee_id' => $employee->id, 'assigned_on' => $data['assigned_on'],
            ], actor: $actor);

            if ($employee->user) {
                $this->notifier->send([$employee->user], new AppNotification('asset',
                    'Company property issued to you', "{$asset->name} ({$asset->tag}) was issued to you.",
                    "/employees/{$employee->reference()}"));
            }

            return $asset->setRelation('holding', $issue);
        });
    }

    /** Take the item back. It returns to the shelf, or goes for repair. */
    public function receive(User $actor, Asset $asset, array $data): Asset
    {
        return DB::transaction(function () use ($actor, $asset, $data) {
            $asset = Asset::lockForUpdate()->findOrFail($asset->id);
            $issue = Equipment::where('asset_id', $asset->id)->whereNull('returned_on')->lockForUpdate()->first();

            if (! $issue || $asset->status !== 'assigned') {
                $this->fail('asset', 'This item is not currently issued.');
            }

            if ($data['returned_on'] < $issue->assigned_on->format('Y-m-d')) {
                $this->fail('returned_on', 'The return cannot be before the item was issued.');
            }

            $outcome = $data['outcome'] ?? 'available';
            $issue->fill(['returned_on' => $data['returned_on'], 'condition_in' => $data['condition']]);
            $issue->notes = $this->joinNotes($issue->notes, $data['notes'] ?? null);
            $issue->save();

            // The saved hook frees the item; set the final state and condition here.
            $asset->forceFill(['status' => $outcome, 'condition' => $data['condition']])->save();
            $this->audit->record('asset.returned', $asset, new: [
                'employee_id' => $issue->employee_id, 'returned_on' => $data['returned_on'],
                'condition' => $data['condition'], 'status' => $outcome,
            ], actor: $actor);

            return $asset;
        });
    }

    /** Move an item that is not with anyone: to repair, back to the shelf, lost, or retired. */
    public function setStatus(User $actor, Asset $asset, string $status, ?string $reason, ?string $on): Asset
    {
        return DB::transaction(function () use ($actor, $asset, $status, $reason, $on) {
            $asset = Asset::lockForUpdate()->findOrFail($asset->id);

            if ($asset->status === 'assigned') {
                $this->fail('status', 'Record the return before changing the status.');
            }

            if ($asset->status === 'retired') {
                $this->fail('status', 'A retired item cannot be changed.');
            }

            if (in_array($status, ['retired', 'lost'], true) && blank($reason)) {
                $this->fail('reason', 'Say why the item is being written off.');
            }

            $old = $asset->status;
            $writtenOff = in_array($status, ['retired', 'lost'], true);
            $asset->forceFill([
                'status' => $status,
                'retired_on' => $writtenOff ? $on : null,
                'retire_reason' => $writtenOff ? $reason : null,
            ])->save();
            $this->audit->record('asset.status_changed', $asset, old: ['status' => $old],
                new: ['status' => $status, 'reason' => $reason], actor: $actor);

            return $asset;
        });
    }

    private function joinNotes(?string $existing, ?string $added): ?string
    {
        $text = trim(($existing ? $existing.' | ' : '').($added ? 'On return: '.$added : ''), ' |');

        return $text === '' ? null : mb_substr($text, 0, 500);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
