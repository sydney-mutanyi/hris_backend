<?php

namespace App\Notifications;

use App\Models\LeaveApplication;

/** A message about a leave application. */
class LeaveNotification extends AppNotification
{
    public function __construct(string $event, string $title, string $body, int $applicationId)
    {
        parent::__construct('leave', $title, $body, '/leave/'.LeaveApplication::referenceFor($applicationId), $event);
    }
}
