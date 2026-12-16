<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationPreference extends Model
{
    /** Categories a person can turn email off for, with their labels. */
    public const CATEGORIES = [
        'leave' => 'Leave',
        'onboarding' => 'Onboarding tasks',
        'recruitment' => 'Interviews',
        'requests' => 'HR requests',
        'announcements' => 'Announcements',
        'expiry' => 'Contracts, probation, document and certificate expiry',
        'performance' => 'Performance reviews',
        'offboarding' => 'Exits and handovers',
        'profile' => 'Personal detail changes',
        'training' => 'Training records',
        'cases' => 'HR matters (disciplinary and grievance)',
    ];

    protected $fillable = ['user_id', 'category', 'email'];

    protected function casts(): array
    {
        return ['email' => 'boolean'];
    }
}
