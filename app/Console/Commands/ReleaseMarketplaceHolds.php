<?php

namespace App\Console\Commands;

use App\Services\MarketplaceHoldService;
use Illuminate\Console\Command;

class ReleaseMarketplaceHolds extends Command
{
    protected $signature = 'marketplace:release-due';

    protected $description = 'Release held marketplace sales to sellers when the buyer review window has passed';

    public function handle(MarketplaceHoldService $holds): int
    {
        $this->info('Released '.$holds->releaseDue().' held sale(s).');

        return self::SUCCESS;
    }
}
