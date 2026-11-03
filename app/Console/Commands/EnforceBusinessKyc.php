<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Services\CustomerKycService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class EnforceBusinessKyc extends Command
{
    protected $signature = 'business-kyc:enforce';

    protected $description = 'Remind businesses to verify and move those past the 3-month deadline back to ordinary users';

    private const REMIND_AT_DAYS = [30, 7, 1];

    public function handle(CustomerKycService $service): int
    {
        if (! Schema::hasColumn('customer', 'business_kyc_deadline_at')) {
            return self::SUCCESS;
        }

        $reverted = 0;
        $reminded = 0;

        Customer::query()
            ->whereNotNull('business_kyc_deadline_at')
            ->whereNull('business_kyc_reverted_at')
            ->where(function ($q) {
                $q->whereNull('kyc_status')->orWhereNotIn('kyc_status', ['verified', 'pending', 'disabled']);
            })
            ->orderBy('customer_id')
            ->chunkById(200, function ($customers) use ($service, &$reverted, &$reminded) {
                foreach ($customers as $customer) {
                    if ($customer->business_kyc_deadline_at->isPast()) {
                        $service->revertBusiness($customer);
                        $reverted++;
                        continue;
                    }

                    $daysLeft = (int) now()->diffInDays($customer->business_kyc_deadline_at, false);
                    if (! in_array($daysLeft, self::REMIND_AT_DAYS, true)) {
                        continue;
                    }

                    $already = CustomerNotification::where('customer_id', $customer->customer_id)
                        ->where('title', 'Verify your business')
                        ->where('created_at', '>=', now()->subHours(20))
                        ->exists();
                    if (! $already) {
                        $service->remind($customer, $daysLeft);
                        $reminded++;
                    }
                }
            }, 'customer_id');

        $this->info("Reverted {$reverted}, reminded {$reminded}.");

        return self::SUCCESS;
    }
}
