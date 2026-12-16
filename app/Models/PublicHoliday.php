<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PublicHoliday extends Model
{
    protected $fillable = ['name', 'date', 'is_recurring'];

    protected $attributes = ['is_recurring' => false];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'is_recurring' => 'boolean'];
    }
}
