<?php

namespace App\Services;

use App\Models\AdvertiserLead;

class AdvertiserLeadScoringService
{
    /**
     * Combine LLM score with deterministic qualification rules.
     *
     * @param  array<string, mixed>  $fields
     */
    public function score(array $fields, ?int $llmScore = null, array $context = []): int
    {
        $score = is_int($llmScore) ? max(0, min(100, $llmScore)) : 20;

        if (! empty($fields['budget_band'])) {
            $score += 12;
            $band = strtolower((string) $fields['budget_band']);
            if (preg_match('/\d{3,}|high|premium|enterprise|\+/', $band)) {
                $score += 10;
            }
        }

        if (! empty($fields['email']) || ! empty($context['has_email'])) {
            $score += 15;
        }

        if (! empty($fields['business_name'])) {
            $score += 8;
        }

        if (! empty($fields['location'])) {
            $score += 5;
        }

        if (! empty($fields['target_audience'])) {
            $score += 5;
        }

        if (! empty($fields['timeline'])) {
            $score += 5;
            $timeline = strtolower((string) $fields['timeline']);
            if (preg_match('/asap|immediate|this week|this month|30|soon/', $timeline)) {
                $score += 12;
            }
        }

        if (! empty($fields['goals'])) {
            $score += 5;
        }

        $page = strtolower((string) ($context['source_page'] ?? ''));
        if (str_contains($page, 'pricing') || str_contains($page, 'calculator') || str_contains($page, 'partnership') || str_contains($page, 'promoted') || str_contains($page, 'sponsored') || str_contains($page, 'featured')) {
            $score += 10;
        }

        if (! empty($context['message_count']) && (int) $context['message_count'] >= 4) {
            $score += 5;
        }

        return max(0, min(100, $score));
    }

    public function nextAction(int $score, array $fields): string
    {
        $band = AdvertiserLead::intentBandFromScore($score);

        if ($band === AdvertiserLead::INTENT_HOT) {
            return 'Sales: call/email within 24h — high-intent advertiser';
        }

        if (empty($fields['email'])) {
            return 'Capture email + marketing consent to start nurture';
        }

        if ($band === AdvertiserLead::INTENT_WARM) {
            return 'Send package recap and follow up in 2 days';
        }

        return 'Continue qualifying — ask budget and timeline';
    }
}
