<?php

use Illuminate\Support\Facades\Schedule;

// Remove expired password and invitation tokens.
Schedule::command('auth:clear-resets users')->daily();
Schedule::command('auth:clear-resets invitations')->daily();

// Monthly accruals and new-year carry-over.
Schedule::command('leave:sync-balances')->dailyAt('01:00');

// Contracts and documents about to expire.
Schedule::command('hr:expiry-alerts')->dailyAt('06:00')->timezone(config('app.org_timezone'));

// Scheduled contracts take effect before the expiry warnings run.
Schedule::command('contracts:activate-due')->dailyAt('00:30')->timezone(config('app.org_timezone'));
