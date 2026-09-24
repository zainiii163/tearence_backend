<?php

namespace App\Services;

use App\Jobs\SendAdvertiserLeadFollowUp;
use App\Mail\AdvertiserLeadFollowUpMail;
use App\Mail\AdvertiserLeadHotAlertMail;
use App\Models\AdvertiserLead;
use App\Models\AdvertiserLeadFollowUp;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AdvertiserLeadFollowUpService
{
    public function scheduleSequence(AdvertiserLead $lead): void
    {
        if ($lead->unsubscribed || ! $lead->marketing_consent || ! $lead->email) {
            return;
        }

        $this->scheduleOne($lead, AdvertiserLeadFollowUp::TYPE_DAY0, now(), 'Your Worldwide Adverts advertising options');

        $day2 = (int) config('advertiser_lead_agent.follow_up_days.day2', 2);
        $day5 = (int) config('advertiser_lead_agent.follow_up_days.day5', 5);

        $this->scheduleOne(
            $lead,
            AdvertiserLeadFollowUp::TYPE_DAY2,
            now()->addDays($day2),
            'Quick answers about advertising on Worldwide Adverts'
        );

        $this->scheduleOne(
            $lead,
            AdvertiserLeadFollowUp::TYPE_DAY5,
            now()->addDays($day5),
            'Ready to go live? Next steps on Worldwide Adverts'
        );

        // Day 0: send immediately (works without a queue worker for local testing)
        $day0 = $lead->followUps()->where('type', AdvertiserLeadFollowUp::TYPE_DAY0)->first();
        if ($day0 && $day0->status === AdvertiserLeadFollowUp::STATUS_SCHEDULED) {
            try {
                $this->send($day0);
            } catch (\Throwable $e) {
                SendAdvertiserLeadFollowUp::dispatch($day0->id);
            }
        }
    }

    public function scheduleOne(AdvertiserLead $lead, string $type, $scheduledAt, string $subject): AdvertiserLeadFollowUp
    {
        return AdvertiserLeadFollowUp::query()->updateOrCreate(
            [
                'advertiser_lead_id' => $lead->id,
                'type' => $type,
            ],
            [
                'status' => AdvertiserLeadFollowUp::STATUS_SCHEDULED,
                'scheduled_at' => $scheduledAt,
                'subject' => $subject,
                'payload' => [
                    'packages' => $lead->recommended_packages,
                    'summary' => $lead->ai_summary,
                    'unsubscribe_token' => $this->unsubscribeToken($lead),
                ],
                'error' => null,
            ]
        );
    }

    public function send(AdvertiserLeadFollowUp $followUp): void
    {
        $lead = $followUp->lead;
        if (! $lead || $lead->unsubscribed || ! $lead->email) {
            $followUp->update(['status' => AdvertiserLeadFollowUp::STATUS_CANCELLED]);

            return;
        }

        if ($followUp->status === AdvertiserLeadFollowUp::STATUS_SENT) {
            return;
        }

        $payload = $followUp->payload ?? [];
        $unsubscribeUrl = rtrim((string) config('advertiser_lead_agent.frontend_base_url'), '/')
            . '/advertise-assistant?unsubscribe=' . urlencode($payload['unsubscribe_token'] ?? $this->unsubscribeToken($lead));

        try {
            Mail::to($lead->email)->send(new AdvertiserLeadFollowUpMail(
                lead: $lead,
                followUpType: $followUp->type,
                subjectLine: $followUp->subject ?: 'Worldwide Adverts',
                packages: $lead->recommended_packages ?? [],
                summary: $lead->ai_summary,
                unsubscribeUrl: $unsubscribeUrl,
            ));

            $followUp->update([
                'status' => AdvertiserLeadFollowUp::STATUS_SENT,
                'sent_at' => now(),
                'error' => null,
            ]);

            if ($lead->stage === AdvertiserLead::STAGE_QUALIFIED || $lead->stage === AdvertiserLead::STAGE_NEW) {
                $lead->update(['stage' => AdvertiserLead::STAGE_NURTURING]);
            }
        } catch (\Throwable $e) {
            Log::error('Advertiser lead follow-up failed', [
                'follow_up_id' => $followUp->id,
                'error' => $e->getMessage(),
            ]);
            $followUp->update([
                'status' => AdvertiserLeadFollowUp::STATUS_FAILED,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function cancelAll(AdvertiserLead $lead): void
    {
        $lead->followUps()
            ->where('status', AdvertiserLeadFollowUp::STATUS_SCHEDULED)
            ->update(['status' => AdvertiserLeadFollowUp::STATUS_CANCELLED]);
    }

    public function alertSalesIfHot(AdvertiserLead $lead): void
    {
        $threshold = (int) config('advertiser_lead_agent.hot_lead_threshold', 70);
        if ($lead->lead_score < $threshold) {
            return;
        }

        $to = config('advertiser_lead_agent.sales_alert_email');
        if (! $to) {
            return;
        }

        try {
            Mail::to($to)->send(new AdvertiserLeadHotAlertMail($lead));
        } catch (\Throwable $e) {
            Log::warning('Hot lead alert email failed: ' . $e->getMessage());
        }
    }

    public function unsubscribeToken(AdvertiserLead $lead): string
    {
        return hash_hmac('sha256', 'lead:' . $lead->id . ':' . ($lead->email ?? ''), (string) config('app.key'));
    }

    public function findByUnsubscribeToken(string $token): ?AdvertiserLead
    {
        // Scan recent consented leads (token includes lead id hash — verify per candidate)
        return AdvertiserLead::query()
            ->whereNotNull('email')
            ->where('marketing_consent', true)
            ->where('unsubscribed', false)
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->first(fn (AdvertiserLead $lead) => hash_equals($this->unsubscribeToken($lead), $token));
    }

    public function processDueFollowUps(int $limit = 50): int
    {
        $due = AdvertiserLeadFollowUp::query()
            ->where('status', AdvertiserLeadFollowUp::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get();

        foreach ($due as $followUp) {
            SendAdvertiserLeadFollowUp::dispatch($followUp->id);
        }

        return $due->count();
    }
}
