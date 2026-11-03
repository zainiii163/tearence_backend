<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\CustomerNotification;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Admin review of member ID / business verification, plus the 3-month business deadline.
 */
class CustomerKycService
{
    public const BUSINESS_GRACE_MONTHS = 3;

    public function approve(Customer $customer): void
    {
        $customer->kyc_status = 'verified';
        $customer->kyc_verified_at = now();
        $customer->kyc_rejection_reason = null;

        // A business that was moved back to an ordinary user gets its account back.
        if ($customer->business_kyc_reverted_at) {
            $customer->user_type = 'business';
            CustomerBusiness::where('customer_id', $customer->customer_id)->update(['status' => 'active']);
            $customer->business_kyc_reverted_at = null;
        }
        $customer->save();

        $this->tell($customer, 'Verification approved', 'Your verification was approved. Thank you.');
    }

    public function reject(Customer $customer, ?string $reason = null): void
    {
        $customer->kyc_status = 'rejected';
        $customer->kyc_rejection_reason = $reason;
        $customer->save();

        $this->tell(
            $customer,
            'Verification not approved',
            'Your verification documents were not approved.'.($reason ? " Reason: {$reason}" : '').' Please upload them again.'
        );
    }

    /** Move a business that missed its deadline back to an ordinary user and hide the business. */
    public function revertBusiness(Customer $customer): void
    {
        $customer->user_type = 'basic';
        $customer->business_kyc_reverted_at = now();
        $customer->save();

        CustomerBusiness::where('customer_id', $customer->customer_id)->update(['status' => 'inactive']);

        $this->tell(
            $customer,
            'Business account moved to ordinary user',
            'We did not receive your business verification within 3 months, so your account is now an ordinary user account and your business page is hidden. Upload your ID and business registration at worldwideadverts.info/kyc-verification to restore it.'
        );
    }

    public function remind(Customer $customer, int $daysLeft): void
    {
        $this->tell(
            $customer,
            'Verify your business',
            "Please upload your ID and business registration within {$daysLeft} day(s), or your account will become an ordinary user account."
        );
    }

    public function tell(Customer $customer, string $title, string $message): void
    {
        try {
            CustomerNotification::notify($customer->customer_id, CustomerNotification::TYPE_SYSTEM, $message, $title, [
                'link' => '/dashboard?tab=account',
            ]);
        } catch (Throwable $e) {
            report($e);
        }
        if ($customer->email) {
            try {
                Mail::raw("Hello,\n\n{$message}\n\nWorld Wide Adverts", fn ($m) => $m->to($customer->email)->subject($title));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
