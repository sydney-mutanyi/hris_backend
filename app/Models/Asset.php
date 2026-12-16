<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A piece of company property. Status changes only through AssetService. */
class Asset extends Model
{
    public const CATEGORIES = [
        'laptop' => 'Laptop or computer', 'phone' => 'Phone or tablet', 'peripheral' => 'Monitor or accessory',
        'printer' => 'Printer or scanner', 'furniture' => 'Furniture', 'appliance' => 'Appliance',
        'tool' => 'Tool or equipment', 'other' => 'Other',
    ];

    public const CONDITIONS = ['new', 'good', 'fair', 'poor'];

    public const STATUSES = ['available', 'assigned', 'in_repair', 'retired', 'lost'];

    protected $fillable = [
        'name', 'category', 'make', 'model', 'serial_number', 'purchased_on', 'purchase_cost',
        'supplier', 'warranty_expires_on', 'location', 'condition', 'notes',
    ];

    protected $attributes = [
        'make' => null, 'model' => null, 'serial_number' => null, 'purchased_on' => null, 'purchase_cost' => null,
        'supplier' => null, 'warranty_expires_on' => null, 'location' => null, 'condition' => 'good',
        'status' => 'available', 'notes' => null, 'retired_on' => null, 'retire_reason' => null,
    ];

    protected function casts(): array
    {
        return [
            'purchased_on' => 'date:Y-m-d', 'warranty_expires_on' => 'date:Y-m-d', 'retired_on' => 'date:Y-m-d',
            'purchase_cost' => 'decimal:2',
        ];
    }

    /** Next free tag such as AST-0042. Call inside a transaction. */
    public static function nextTag(): string
    {
        $last = static::query()->lockForUpdate()->orderByDesc('id')->value('tag');
        $number = $last && preg_match('/(\d+)$/', $last, $m) ? (int) $m[1] + 1 : 1;

        return sprintf('AST-%04d', $number);
    }

    public function holding(): HasOne
    {
        return $this->hasOne(Equipment::class)->whereNull('returned_on')->latestOfMany('assigned_on');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Equipment::class)->orderByDesc('assigned_on')->orderByDesc('id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
