<?php

namespace App\Console\Commands;

use App\Models\PlatformActivityEvent;
use Illuminate\Console\Command;

class PrunePlatformActivity extends Command
{
    protected $signature = 'platform:prune-activity {--days= : Override the configured retention window}';

    protected $description = 'Delete platform activity events older than the retention window';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('platform_activity.retention_days', 180)));
        $deleted = PlatformActivityEvent::where('created_at', '<', now()->subDays($days))->delete();

        $this->info("Pruned {$deleted} platform activity event(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
