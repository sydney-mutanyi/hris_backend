<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmergencyContact extends Model
{
    protected $table = 'employee_emergency_contacts';

    protected $fillable = ['name', 'relationship', 'phone', 'priority'];
}
