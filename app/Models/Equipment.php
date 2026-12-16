<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One issue of an item to an employee. Linked to the asset register when asset_id is set. */
class Equipment extends Model
{
    protected $table = 'employee_equipment';

    protected $fillable = [
        'employee_id', 'asset_id', 'item', 'serial_number', 'notes', 'assigned_on', 'returned_on', 'assigned_by',
        'condition_out', 'condition_in',
    ];

    protected $attributes = [
        'serial_number' => null, 'notes' => null, 'returned_on' => null,
        'asset_id' => null, 'condition_out' => null, 'condition_in' => null,
    ];

    protected function casts(): array
    {
        return ['assigned_on' => 'date:Y-m-d', 'returned_on' => 'date:Y-m-d'];
    }

    /**
     * Handing an item back, from any screen or from the exit checklist, frees
     * it on the asset register; undoing the return takes it again.
     */
    protected static function booted(): void
    {
        static::saved(function (Equipment $e) {
            if (! $e->asset_id || ! $e->wasChanged('returned_on')) {
                return;
            }

            Asset::whereKey($e->asset_id)
                ->where('status', $e->returned_on ? 'assigned' : 'available')
                ->update(['status' => $e->returned_on ? 'available' : 'assigned']);
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}
