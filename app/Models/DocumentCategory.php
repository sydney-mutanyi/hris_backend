<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentCategory extends Model
{
    protected $fillable = ['name', 'visible_to_employee', 'requires_expiry', 'is_active'];

    protected $attributes = ['visible_to_employee' => true, 'requires_expiry' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['visible_to_employee' => 'boolean', 'requires_expiry' => 'boolean', 'is_active' => 'boolean'];
    }
}
