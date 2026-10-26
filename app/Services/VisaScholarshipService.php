<?php

namespace App\Services;

use App\Models\CustomerNotification;
use App\Models\VisaScholarship;
use Throwable;

/**
 * Admin review of member-posted visas and scholarships.
 */
class VisaScholarshipService
{
    public function approve(VisaScholarship $post, ?int $reviewerId = null): void
    {
        $post->update([
            'status' => VisaScholarship::STATUS_APPROVED,
            'rejection_reason' => null,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
        ]);

        $this->notify(
            $post,
            'visa_scholarship_approved',
            'Your post is live',
            "\"{$post->title}\" was approved and now shows in Visas & Scholarships."
        );
    }

    public function reject(VisaScholarship $post, ?string $reason = null, ?int $reviewerId = null): void
    {
        $post->update([
            'status' => VisaScholarship::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
        ]);

        $this->notify(
            $post,
            'visa_scholarship_rejected',
            'Post not approved',
            "\"{$post->title}\" was not approved.".($reason ? " Reason: {$reason}" : '')
        );
    }

    private function notify(VisaScholarship $post, string $type, string $title, string $message): void
    {
        if (! $post->customer_id) {
            return;
        }
        try {
            CustomerNotification::notify($post->customer_id, $type, $message, $title, [
                'link' => '/visas-scholarships?mine=1',
            ]);
        } catch (Throwable $e) {
            // Notifications table may be missing on older installs; never block the review.
            report($e);
        }
    }
}
