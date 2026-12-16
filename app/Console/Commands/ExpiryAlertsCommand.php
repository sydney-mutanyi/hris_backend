<?php

namespace App\Console\Commands;

use App\Services\ExpiryService;
use Illuminate\Console\Command;

class ExpiryAlertsCommand extends Command
{
    protected $signature = 'hr:expiry-alerts';

    protected $description = 'Warn about contracts and documents that are about to expire';

    public function handle(ExpiryService $expiry): int
    {
        $this->info("Warnings sent: {$expiry->sendDue()}.");

        return self::SUCCESS;
    }
}
