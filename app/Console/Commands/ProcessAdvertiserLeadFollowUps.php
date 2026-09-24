<?php

namespace App\Console\Commands;

use App\Services\AdvertiserLeadFollowUpService;
use Illuminate\Console\Command;

class ProcessAdvertiserLeadFollowUps extends Command
{
    protected $signature = 'advertiser-leads:process-follow-ups {--limit=50}';

    protected $description = 'Dispatch due advertiser lead nurture emails';

    public function handle(AdvertiserLeadFollowUpService $service): int
    {
        $count = $service->processDueFollowUps((int) $this->option('limit'));
        $this->info("Dispatched {$count} advertiser lead follow-up job(s).");

        return self::SUCCESS;
    }
}
