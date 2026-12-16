<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveType extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'code', 'description', 'is_paid', 'requires_attachment', 'is_active'];

    protected $attributes = ['description' => null, 'is_paid' => true, 'requires_attachment' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_paid' => 'boolean', 'requires_attachment' => 'boolean', 'is_active' => 'boolean'];
    }

    public function policies(): HasMany
    {
        return $this->hasMany(LeavePolicy::class);
    }
}
