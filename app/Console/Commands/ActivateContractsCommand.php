<?php

namespace App\Console\Commands;

use App\Services\ContractService;
use Illuminate\Console\Command;

class ActivateContractsCommand extends Command
{
    protected $signature = 'contracts:activate-due';

    protected $description = 'Bring scheduled contracts into force on their start date';

    public function handle(ContractService $contracts): int
    {
        $this->info("Contracts due: {$contracts->activateDue()}.");

        return self::SUCCESS;
    }
}
