<?php

namespace App\Console\Commands;

use App\Services\AdvertExpiryService;
use Illuminate\Console\Command;

class ExpireAdvertsByPlan extends Command
{
    protected $signature = 'ads:expire-by-plan';

    protected $description = 'Switch off adverts past their plan limit (free 1 week, subscribers 30 days or until sold, jobs 30 days)';

    public function handle(AdvertExpiryService $service): int
    {
        $counts = $service->run();
        $this->info('Expired: '.json_encode($counts));

        return 0;
    }
}
