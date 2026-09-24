<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvertiserLead;
use App\Models\AdvertiserLeadConversation;
use App\Models\AdvertiserLeadMessage;
use App\Services\AdvertiserLeadAgentService;
use App\Services\AdvertiserLeadFollowUpService;
use App\Services\AdvertiserLeadScoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdvertiserLeadController extends Controller
{
    public function __construct(
        protected AdvertiserLeadAgentService $agent,
        protected AdvertiserLeadFollowUpService $followUps,
        protected AdvertiserLeadScoringService $scoring,
    ) {}

    public function config(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => (bool) config('advertiser_lead_agent.enabled', true),
            ],
        ]);
    }

    public function startSession(Request $request): JsonResponse
    {
        if (! config('advertiser_lead_agent.enabled', true)) {
            return response()->json([
                'success' => false,
                'message' => 'Advertising assistant is temporarily unavailable.',
            ], 503);
        }

        $validator = Validator::make($request->all(), [
            'source_page' => 'nullable|string|max:500',
            'utm' => 'nullable|array',
            'utm.utm_source' => 'nullable|string|max:100',
            'utm.utm_medium' => 'nullable|string|max:100',
            'utm.utm_campaign' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $lead = AdvertiserLead::create([
            'stage' => AdvertiserLead::STAGE_NEW,
            'intent_band' => AdvertiserLead::INTENT_COLD,
            'lead_score' => 0,
            'source_page' => $request->input('source_page'),
            'utm' => $request->input('utm'),
            'ip_hash' => $request->ip() ? hash('sha256', $request->ip() . config('app.key')) : null,
            'next_action' => 'Continue AI qualification',
        ]);

        $conversation = AdvertiserLeadConversation::create([
            'advertiser_lead_id' => $lead->id,
            'session_token' => AdvertiserLeadConversation::generateToken(),
            'status' => AdvertiserLeadConversation::STATUS_OPEN,
            'source_page' => $request->input('source_page'),
            'utm' => $request->input('utm'),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'messages_count' => 0,
            'packages_shown' => [],
            'packages_clicked' => [],
        ]);

        $opening = $this->agent->openingMessage([
            'source_page' => $request->input('source_page'),
        ]);

        $assistantMsg = AdvertiserLeadMessage::create([
            'conversation_id' => $conversation->id,
            'role' => AdvertiserLeadMessage::ROLE_ASSISTANT,
            'content' => $opening,
            'metadata' => ['type' => 'opening'],
        ]);

        $conversation->update([
            'messages_count' => 1,
            'last_message_at' => now(),
        ]);

        $lead->update(['stage' => AdvertiserLead::STAGE_QUALIFYING]);

        return response()->json([
            'success' => true,
            'data' => [
                'session_token' => $conversation->session_token,
                'lead_id' => $lead->id,
                'message' => $this->formatMessage($assistantMsg),
                'lead' => $this->publicLead($lead),
            ],
        ], 201);
    }

    public function showSession(string $token): JsonResponse
    {
        $conversation = $this->findConversation($token);
        if (! $conversation) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        $messages = $conversation->messages()->orderBy('id')->get()->map(fn ($m) => $this->formatMessage($m));

        return response()->json([
            'success' => true,
            'data' => [
                'session_token' => $conversation->session_token,
                'status' => $conversation->status,
                'messages' => $messages,
                'lead' => $this->publicLead($conversation->lead),
                'packages_shown' => $conversation->packages_shown ?? [],
            ],
        ]);
    }

    public function sendMessage(Request $request, string $token): JsonResponse
    {
        $conversation = $this->findConversation($token);
        if (! $conversation) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'message' => 'required|string|min:1|max:4000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $lead = $conversation->lead;
        $userText = trim($request->input('message'));

        AdvertiserLeadMessage::create([
            'conversation_id' => $conversation->id,
            'role' => AdvertiserLeadMessage::ROLE_USER,
            'content' => $userText,
            'metadata' => null,
        ]);

        $history = $conversation->messages()
            ->orderBy('id')
            ->get(['role', 'content'])
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])
            ->all();

        // Exclude the message we just added from "prior" — agent receives userMessage separately
        array_pop($history);

        $fields = $this->leadFields($lead);
        $result = $this->agent->reply($userText, $history, $fields, [
            'source_page' => $conversation->source_page ?: $lead->source_page,
            'has_email' => (bool) $lead->email,
            'message_count' => $conversation->messages_count + 1,
        ]);

        $this->applyExtractedFields($lead, $result['extracted_fields'] ?? []);
        $score = (int) ($result['lead_score'] ?? $lead->lead_score);
        $lead->applyScore($score);
        $lead->recommended_packages = $result['recommended_packages'] ?? $lead->recommended_packages;
        $lead->ai_summary = $this->buildSummary($lead, $result);
        $lead->next_action = $this->scoring->nextAction($score, $this->leadFields($lead));
        if ($lead->stage === AdvertiserLead::STAGE_NEW) {
            $lead->stage = AdvertiserLead::STAGE_QUALIFYING;
        }
        if (($result['ready_for_email_capture'] ?? false) && $lead->stage === AdvertiserLead::STAGE_QUALIFYING) {
            $lead->stage = AdvertiserLead::STAGE_QUALIFIED;
        }
        $lead->save();

        $assistantMsg = AdvertiserLeadMessage::create([
            'conversation_id' => $conversation->id,
            'role' => AdvertiserLeadMessage::ROLE_ASSISTANT,
            'content' => $result['reply'],
            'metadata' => [
                'recommended_packages' => $result['recommended_packages'] ?? [],
                'lead_score' => $score,
                'ready_for_email_capture' => (bool) ($result['ready_for_email_capture'] ?? false),
                'next_question' => $result['next_question'] ?? null,
                'drop_off_step' => $result['drop_off_step'] ?? null,
            ],
        ]);

        $shown = collect($conversation->packages_shown ?? [])
            ->merge(collect($result['recommended_packages'] ?? [])->pluck('slug'))
            ->unique()
            ->values()
            ->all();

        $conversation->update([
            'messages_count' => $conversation->messages_count + 2,
            'last_message_at' => now(),
            'last_drop_off_step' => $result['drop_off_step'] ?? $conversation->last_drop_off_step,
            'packages_shown' => $shown,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'message' => $this->formatMessage($assistantMsg),
                'lead' => $this->publicLead($lead->fresh()),
                'recommended_packages' => $result['recommended_packages'] ?? [],
                'ready_for_email_capture' => (bool) ($result['ready_for_email_capture'] ?? false),
            ],
        ]);
    }

    public function capture(Request $request, string $token): JsonResponse
    {
        $conversation = $this->findConversation($token);
        if (! $conversation) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'nullable|string|max:120',
            'email' => 'required|email|max:190',
            'phone' => 'nullable|string|max:50',
            'marketing_consent' => 'accepted',
        ], [
            'marketing_consent.accepted' => 'Please agree to receive the advertising recap by email.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $lead = $conversation->lead;
        $lead->fill([
            'name' => $request->input('name') ?: $lead->name,
            'email' => strtolower(trim($request->input('email'))),
            'phone' => $request->input('phone') ?: $lead->phone,
            'marketing_consent' => true,
            'unsubscribed' => false,
            'email_captured_at' => now(),
        ]);

        $fields = $this->leadFields($lead);
        $score = $this->scoring->score($fields, $lead->lead_score, [
            'source_page' => $conversation->source_page,
            'has_email' => true,
            'message_count' => $conversation->messages_count,
        ]);
        $lead->applyScore($score);
        $lead->next_action = $this->scoring->nextAction($score, $fields);
        if (in_array($lead->stage, [AdvertiserLead::STAGE_NEW, AdvertiserLead::STAGE_QUALIFYING], true)) {
            $lead->stage = AdvertiserLead::STAGE_QUALIFIED;
        }
        $lead->save();

        $this->followUps->scheduleSequence($lead->fresh());
        $this->followUps->alertSalesIfHot($lead->fresh());

        return response()->json([
            'success' => true,
            'message' => 'Thanks — we will email your package recap shortly.',
            'data' => [
                'lead' => $this->publicLead($lead->fresh()),
            ],
        ]);
    }

    public function trackClick(Request $request, string $token): JsonResponse
    {
        $conversation = $this->findConversation($token);
        if (! $conversation) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        $slug = (string) $request->input('package_slug', '');
        if ($slug === '') {
            return response()->json(['success' => false, 'message' => 'package_slug required'], 422);
        }

        $clicked = collect($conversation->packages_clicked ?? [])->push($slug)->unique()->values()->all();
        $conversation->update(['packages_clicked' => $clicked]);

        return response()->json(['success' => true]);
    }

    public function unsubscribe(Request $request, ?string $token = null): JsonResponse
    {
        $unsubscribeToken = $request->input('token') ?: $token;
        if (! $unsubscribeToken) {
            return response()->json(['success' => false, 'message' => 'Missing unsubscribe token.'], 422);
        }

        $lead = $this->followUps->findByUnsubscribeToken((string) $unsubscribeToken);
        if (! $lead) {
            // Also allow session token path
            $conversation = $this->findConversation((string) $unsubscribeToken);
            $lead = $conversation?->lead;
        }

        if (! $lead) {
            return response()->json(['success' => false, 'message' => 'Lead not found.'], 404);
        }

        $lead->update(['unsubscribed' => true, 'marketing_consent' => false]);
        $this->followUps->cancelAll($lead);

        return response()->json([
            'success' => true,
            'message' => 'You have been unsubscribed from advertising follow-up emails.',
        ]);
    }

    protected function findConversation(string $token): ?AdvertiserLeadConversation
    {
        return AdvertiserLeadConversation::query()
            ->with('lead')
            ->where('session_token', $token)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function leadFields(AdvertiserLead $lead): array
    {
        return array_filter([
            'business_name' => $lead->business_name,
            'industry' => $lead->industry,
            'target_audience' => $lead->target_audience,
            'location' => $lead->location,
            'budget_band' => $lead->budget_band,
            'goals' => $lead->goals,
            'timeline' => $lead->timeline,
            'email' => $lead->email,
            'name' => $lead->name,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function applyExtractedFields(AdvertiserLead $lead, array $fields): void
    {
        $map = [
            'business_name', 'industry', 'target_audience', 'location',
            'budget_band', 'goals', 'timeline', 'name', 'phone',
        ];
        foreach ($map as $key) {
            if (! empty($fields[$key])) {
                $lead->{$key} = is_string($fields[$key]) ? mb_substr($fields[$key], 0, 255) : $fields[$key];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function buildSummary(AdvertiserLead $lead, array $result): string
    {
        $parts = [];
        if ($lead->business_name || $lead->industry) {
            $parts[] = 'Business: ' . ($lead->business_name ?: $lead->industry);
        }
        if ($lead->target_audience) {
            $parts[] = 'Audience: ' . $lead->target_audience;
        }
        if ($lead->location) {
            $parts[] = 'Location: ' . $lead->location;
        }
        if ($lead->budget_band) {
            $parts[] = 'Budget: ' . $lead->budget_band;
        }
        if ($lead->goals) {
            $parts[] = 'Goals: ' . $lead->goals;
        }
        if ($lead->timeline) {
            $parts[] = 'Timeline: ' . $lead->timeline;
        }

        return implode("\n", $parts) ?: ($result['reply'] ?? '');
    }

    protected function formatMessage(AdvertiserLeadMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'metadata' => $message->metadata,
            'created_at' => optional($message->created_at)->toIso8601String(),
        ];
    }

    protected function publicLead(AdvertiserLead $lead): array
    {
        return [
            'id' => $lead->id,
            'name' => $lead->name,
            'email' => $lead->email,
            'business_name' => $lead->business_name,
            'industry' => $lead->industry,
            'target_audience' => $lead->target_audience,
            'location' => $lead->location,
            'budget_band' => $lead->budget_band,
            'goals' => $lead->goals,
            'timeline' => $lead->timeline,
            'lead_score' => $lead->lead_score,
            'intent_band' => $lead->intent_band,
            'stage' => $lead->stage,
            'recommended_packages' => $lead->recommended_packages ?? [],
            'has_email' => (bool) $lead->email,
            'marketing_consent' => (bool) $lead->marketing_consent,
        ];
    }
}
