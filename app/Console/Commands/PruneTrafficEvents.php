<?php

namespace App\Console\Commands;

use App\Models\TrafficEvent;
use Illuminate\Console\Command;

class PruneTrafficEvents extends Command
{
    protected $signature = 'traffic:prune {--days= : Override the configured retention window}';

    protected $description = 'Delete traffic analytics events older than the retention window';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('traffic.retention_days', 90)));
        $deleted = TrafficEvent::where('created_at', '<', now()->subDays($days))->delete();

        $this->info("Pruned {$deleted} traffic event(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
