<?php

namespace App\Models;

use App\Enums\ApproverType;
use Illuminate\Database\Eloquent\Model;

class LeavePolicyStep extends Model
{
    public $timestamps = false;

    protected $fillable = ['sequence', 'approver_type'];

    protected function casts(): array
    {
        return ['approver_type' => ApproverType::class, 'sequence' => 'integer'];
    }
}
