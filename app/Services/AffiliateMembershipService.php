<?php

namespace App\Services;

use App\Models\AffiliateMembership;
use App\Models\CustomerNotification;
use Throwable;

/**
 * Approve / reject affiliate programme members and tell them in-app.
 */
class AffiliateMembershipService
{
    public function approve(AffiliateMembership $membership, ?int $reviewerId = null): void
    {
        $membership->update([
            'status' => AffiliateMembership::STATUS_APPROVED,
            'rejection_reason' => null,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
        ]);

        $this->notify(
            $membership->customer_id,
            'affiliate_membership_approved',
            'You are now a Worldwide Adverts affiliate',
            'Your affiliate application was approved. You can now get hop links for Worldwide Adverts products and apply to promote other businesses in the affiliate marketplace.'
        );
    }

    public function reject(AffiliateMembership $membership, ?string $reason = null, ?int $reviewerId = null): void
    {
        $membership->update([
            'status' => AffiliateMembership::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
        ]);

        $this->notify(
            $membership->customer_id,
            'affiliate_membership_rejected',
            'Affiliate application not approved',
            'Your affiliate application was not approved'.($reason ? ': '.$reason : '.').' You can update your details and apply again from your dashboard.'
        );
    }

    public function notify(int $customerId, string $type, string $title, string $message, array $data = []): void
    {
        try {
            CustomerNotification::notify($customerId, $type, $message, $title, $data + ['link' => '/dashboard?tab=affiliates']);
        } catch (Throwable $e) {
            // Notifications table may be missing on older installs; never block the action.
            report($e);
        }
    }
}
