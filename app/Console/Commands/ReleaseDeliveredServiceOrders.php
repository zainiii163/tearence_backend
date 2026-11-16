<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\ServiceOrderController;
use App\Models\ServiceOrder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Pays the provider when the buyer has not confirmed or disputed within the review window.
 */
class ReleaseDeliveredServiceOrders extends Command
{
    protected $signature = 'service-orders:release-delivered';

    protected $description = 'Release held service order money after the buyer review window has passed';

    public function handle(): int
    {
        if (! Schema::hasColumn('service_orders', 'delivered_at')) {
            return self::SUCCESS;
        }

        $controller = app(ServiceOrderController::class);
        $released = 0;

        ServiceOrder::query()
            ->where('status', 'in_progress')
            ->where('payment_status', 'paid')
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '<=', now()->subDays(ServiceOrderController::AUTO_RELEASE_DAYS))
            ->each(function (ServiceOrder $order) use ($controller, &$released) {
                $controller->releaseOrder($order);
                $released++;
            });

        $this->info("Released {$released} service order(s).");

        return self::SUCCESS;
    }
}
