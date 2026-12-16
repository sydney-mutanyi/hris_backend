<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CandidateDocument extends Model
{
    protected $fillable = ['title', 'path', 'original_name', 'uploaded_by'];

    protected $hidden = ['path'];
}
