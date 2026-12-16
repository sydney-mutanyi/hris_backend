<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PerformanceRatingLevel extends Model
{
    protected $fillable = ['value', 'label', 'description'];

    protected $attributes = ['description' => null];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    /** @return list<array{value: int, label: string, description: ?string}> */
    public static function scale(): array
    {
        return self::query()->orderBy('value')->get()
            ->map(fn (self $l) => ['value' => $l->value, 'label' => $l->label, 'description' => $l->description])
            ->all();
    }
}
