<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeContact extends Model
{
    protected $fillable = ['type', 'full_name', 'relationship', 'phone', 'email', 'address'];
}
