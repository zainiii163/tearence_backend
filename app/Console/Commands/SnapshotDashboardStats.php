<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\DashboardPerformanceService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Records each customer's running view/save/enquiry totals for today, so the dashboard
 * "Weekly views" chart has a point for every day even when they do not log in.
 */
class SnapshotDashboardStats extends Command
{
    protected $signature = 'dashboard:snapshot-stats';

    protected $description = 'Save today\'s advert totals per customer for the weekly views chart';

    public function handle(DashboardPerformanceService $performance): int
    {
        $done = 0;
        Customer::query()->orderBy('customer_id')->chunkById(100, function ($customers) use ($performance, &$done) {
            foreach ($customers as $customer) {
                try {
                    $performance->forCustomer($customer)->snapshot();
                    $done++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }, 'customer_id');

        $this->info("Saved dashboard stats for {$done} customers.");

        return self::SUCCESS;
    }
}
