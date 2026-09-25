<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AdvertiserLeadAgentService
{
    protected string $provider;
    protected array $config;

    public function __construct(
        protected AdvertiserPackageRecommendationService $packages,
        protected AdvertiserLeadScoringService $scoring,
    ) {
        $this->config = config('advertiser_lead_agent', []);
        $this->provider = $this->config['provider'] ?? 'openai';
    }

    /**
     * Run one assistant turn. Returns structured payload for the API.
     *
     * @param  array<int, array{role:string,content:string}>  $history
     * @param  array<string, mixed>  $leadFields
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function reply(string $userMessage, array $history, array $leadFields = [], array $context = []): array
    {
        if (! ($this->config['enabled'] ?? true)) {
            return $this->mockTurn($userMessage, $leadFields, $context);
        }

        if ($this->dailySpendExceeded()) {
            Log::info('Advertiser lead agent daily spend cap reached — using mock');
            return $this->mockTurn($userMessage, $leadFields, $context);
        }

        $catalog = $this->packages->catalogSummaryForPrompt();
        $system = $this->systemPrompt($catalog);
        $messages = [
            ['role' => 'system', 'content' => $system],
        ];

        foreach (array_slice($history, -12) as $msg) {
            $role = $msg['role'] === 'assistant' ? 'assistant' : 'user';
            $messages[] = ['role' => $role, 'content' => $msg['content']];
        }

        $messages[] = [
            'role' => 'user',
            'content' => $userMessage . "\n\nCurrent known fields (JSON): " . json_encode($leadFields),
        ];

        $raw = $this->callProvider($messages);
        $parsed = $this->parseResponse($raw);

        $extracted = array_merge($leadFields, array_filter($parsed['extracted_fields'] ?? [], fn ($v) => $v !== null && $v !== ''));
        $preferredSlugs = $parsed['recommended_package_slugs'] ?? [];
        $recommendations = $this->packages->recommend($extracted, is_array($preferredSlugs) ? $preferredSlugs : []);

        $llmScore = isset($parsed['lead_score']) ? (int) $parsed['lead_score'] : null;
        $score = $this->scoring->score($extracted, $llmScore, $context);

        $this->bumpDailySpendEstimate();

        return [
            'reply' => (string) ($parsed['reply'] ?? 'Thanks — tell me a bit more about your business and advertising goals.'),
            'extracted_fields' => $extracted,
            'recommended_packages' => $recommendations,
            'lead_score' => $score,
            'next_question' => $parsed['next_question'] ?? null,
            'ready_for_email_capture' => (bool) ($parsed['ready_for_email_capture'] ?? $this->looksReady($extracted)),
            'drop_off_step' => $parsed['drop_off_step'] ?? $this->inferDropOff($extracted),
        ];
    }

    public function openingMessage(array $context = []): string
    {
        $hint = $this->pageHint($context['source_page'] ?? null);

        return "Hi — I'm the Worldwide Adverts advertising assistant. "
            . "I can help you pick the right package for your business, 24/7.\n\n"
            . 'Quick start: what do you sell or promote'
            . ($hint !== '' ? " ({$hint})" : '')
            . ', and who are you trying to reach?';
    }

    /**
     * Friendly page mention. Homepage and unknown paths stay blank so the
     * greeting never shows a raw URL like "/".
     */
    protected function pageHint(?string $sourcePage): string
    {
        $raw = trim((string) $sourcePage);
        if ($raw === '') {
            return '';
        }

        $path = parse_url($raw, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            $path = $raw;
        }
        $path = '/'.ltrim(strtolower($path), '/');
        $path = rtrim($path, '/') ?: '/';

        if ($path === '/') {
            return '';
        }

        $labels = [
            '/jobs' => 'the jobs section',
            '/property' => 'the property section',
            '/properties' => 'the property section',
            '/vehicles' => 'the vehicles section',
            '/services' => 'the services section',
            '/books' => 'the books section',
            '/events' => 'the events section',
            '/communities' => 'communities',
            '/business' => 'business pages',
            '/pricing' => 'pricing',
            '/advertise' => 'advertise',
        ];

        foreach ($labels as $prefix => $label) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return "I see you're looking at {$label}";
            }
        }

        return '';
    }

    protected function systemPrompt(string $catalog): string
    {
        return <<<PROMPT
You are the Worldwide Adverts (WWA) advertiser acquisition assistant.
Your job is to qualify businesses who want to advertise on WWA, recommend packages, and capture intent.

Ask short, friendly questions (one or two at a time) to learn:
- business name / what they sell
- industry / category
- target audience
- location / geo focus
- advertising budget band (e.g. under \$50, \$50-200, \$200-500, \$500+)
- goals (leads, brand, hiring, sales)
- timeline (ASAP, this month, exploring)

When you have enough, recommend 1–3 packages from the catalog by slug.
Never invent prices — use the catalog.
Be concise. Do not mention you are an AI model unless asked.
Encourage leaving an email for a written recap when qualification is mostly complete.

Available packages:
{$catalog}

Respond with ONLY valid JSON:
{
  "reply": "message shown to the visitor",
  "extracted_fields": {
    "business_name": null,
    "industry": null,
    "target_audience": null,
    "location": null,
    "budget_band": null,
    "goals": null,
    "timeline": null
  },
  "recommended_package_slugs": [],
  "lead_score": 0,
  "next_question": "optional next focus",
  "ready_for_email_capture": false,
  "drop_off_step": "business|audience|location|budget|goals|timeline|email|done"
}
PROMPT;
    }

    /**
     * @param  array<int, array{role:string,content:string}>  $messages
     */
    protected function callProvider(array $messages): string
    {
        return match ($this->provider) {
            'openai' => $this->callOpenAI($messages),
            'anthropic' => $this->callAnthropic($messages),
            default => $this->mockRaw(),
        };
    }

    /**
     * @param  array<int, array{role:string,content:string}>  $messages
     */
    protected function callOpenAI(array $messages): string
    {
        $apiKey = $this->config['openai_api_key'] ?? null;
        if (! $apiKey) {
            Log::warning('Advertiser lead agent: OPENAI_API_KEY missing — mock mode');

            return $this->mockRaw();
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(45)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->config['openai_model'] ?? 'gpt-4o-mini',
                'messages' => $messages,
                'temperature' => 0.5,
                'max_tokens' => 900,
                'response_format' => ['type' => 'json_object'],
            ]);

            if ($response->successful()) {
                return (string) $response->json('choices.0.message.content');
            }

            Log::warning('Advertiser lead OpenAI error: ' . $response->body());

            return $this->mockRaw();
        } catch (\Throwable $e) {
            Log::warning('Advertiser lead OpenAI failed: ' . $e->getMessage());

            return $this->mockRaw();
        }
    }

    /**
     * @param  array<int, array{role:string,content:string}>  $messages
     */
    protected function callAnthropic(array $messages): string
    {
        $apiKey = $this->config['anthropic_api_key'] ?? null;
        if (! $apiKey) {
            return $this->mockRaw();
        }

        $system = '';
        $chat = [];
        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system = $msg['content'];
                continue;
            }
            $chat[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'Content-Type' => 'application/json',
            ])->timeout(45)->post('https://api.anthropic.com/v1/messages', [
                'model' => $this->config['anthropic_model'] ?? 'claude-3-5-sonnet-20241022',
                'max_tokens' => 900,
                'system' => $system,
                'messages' => $chat,
            ]);

            if ($response->successful()) {
                return (string) $response->json('content.0.text');
            }

            return $this->mockRaw();
        } catch (\Throwable $e) {
            Log::warning('Advertiser lead Anthropic failed: ' . $e->getMessage());

            return $this->mockRaw();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseResponse(string $raw): array
    {
        $data = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
            return $data;
        }

        // Try extract JSON block
        if (preg_match('/\{.*\}/s', $raw, $m)) {
            $data = json_decode($m[0], true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
                return $data;
            }
        }

        return json_decode($this->mockRaw(), true) ?: [];
    }

    protected function mockRaw(): string
    {
        return json_encode([
            'reply' => "Thanks! To recommend the best Worldwide Adverts package, could you share:\n1) What your business offers\n2) Rough monthly ad budget (e.g. under \$50, \$50–200, \$200+)\n3) Where your customers are located?",
            'extracted_fields' => [
                'business_name' => null,
                'industry' => null,
                'target_audience' => null,
                'location' => null,
                'budget_band' => null,
                'goals' => null,
                'timeline' => null,
            ],
            'recommended_package_slugs' => [],
            'lead_score' => 25,
            'next_question' => 'business',
            'ready_for_email_capture' => false,
            'drop_off_step' => 'business',
        ]);
    }

    /**
     * @param  array<string, mixed>  $leadFields
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function mockTurn(string $userMessage, array $leadFields, array $context): array
    {
        $extracted = $this->heuristicExtract($userMessage, $leadFields);
        $recommendations = $this->packages->recommend($extracted);
        $score = $this->scoring->score($extracted, 30, $context);

        $missing = $this->inferDropOff($extracted);
        $reply = match ($missing) {
            'budget' => 'Got it. What advertising budget are you considering — under $50, $50–200, $200–500, or $500+ per month?',
            'location' => 'Thanks. Which countries or regions do you want to reach?',
            'audience' => 'Who is your ideal customer or target audience?',
            'goals' => 'What is the main goal — more leads, brand awareness, hiring, or direct sales?',
            'timeline' => 'When do you want ads to go live — ASAP, this month, or still exploring?',
            'email', 'done' => 'Based on what you shared, here are packages that fit. Leave your email and I will send a written recap with next steps.',
            default => 'Tell me a bit about your business and what you want to advertise on Worldwide Adverts.',
        };

        return [
            'reply' => $reply,
            'extracted_fields' => $extracted,
            'recommended_packages' => $recommendations,
            'lead_score' => $score,
            'next_question' => $missing,
            'ready_for_email_capture' => $this->looksReady($extracted),
            'drop_off_step' => $missing,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function heuristicExtract(string $message, array $fields): array
    {
        $text = strtolower($message);

        if (preg_match('/\$?\s*(\d+)\s*-\s*\$?\s*(\d+)/', $text, $m)) {
            $fields['budget_band'] = '$' . $m[1] . '-' . $m[2];
        } elseif (preg_match('/under\s*\$?\s*(\d+)/', $text, $m) || preg_match('/<\s*\$?\s*(\d+)/', $text, $m)) {
            $fields['budget_band'] = 'under $' . $m[1];
        } elseif (preg_match('/\$\s*(\d+)\+/', $text, $m)) {
            $fields['budget_band'] = '$' . $m[1] . '+';
        } elseif (str_contains($text, 'low budget') || str_contains($text, 'cheap') || str_contains($text, 'free')) {
            $fields['budget_band'] = 'under $50';
        }

        if (preg_match('/\b(asap|this week|this month|exploring)\b/', $text, $m)) {
            $fields['timeline'] = $m[1];
        }

        if (preg_match('/\b(leads?|brand|hiring|sales|awareness)\b/', $text, $m)) {
            $fields['goals'] = $m[1];
        }

        if (empty($fields['business_name']) && mb_strlen($message) > 8 && ! str_contains($text, 'budget')) {
            // Soft capture first answer as business context
            if (empty($fields['industry'])) {
                $fields['industry'] = mb_substr(trim($message), 0, 120);
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function looksReady(array $fields): bool
    {
        $filled = 0;
        foreach (['industry', 'budget_band', 'location', 'goals', 'target_audience', 'business_name'] as $key) {
            if (! empty($fields[$key])) {
                $filled++;
            }
        }

        return $filled >= 3;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function inferDropOff(array $fields): string
    {
        if (empty($fields['industry']) && empty($fields['business_name'])) {
            return 'business';
        }
        if (empty($fields['target_audience'])) {
            return 'audience';
        }
        if (empty($fields['location'])) {
            return 'location';
        }
        if (empty($fields['budget_band'])) {
            return 'budget';
        }
        if (empty($fields['goals'])) {
            return 'goals';
        }
        if (empty($fields['timeline'])) {
            return 'timeline';
        }

        return 'email';
    }

    protected function dailySpendExceeded(): bool
    {
        $cap = (float) ($this->config['daily_spend_cap_usd'] ?? 25);
        if ($cap <= 0) {
            return false;
        }
        $spent = (float) Cache::get($this->spendCacheKey(), 0);

        return $spent >= $cap;
    }

    protected function bumpDailySpendEstimate(): void
    {
        // Rough estimate ~$0.01 per turn for mini models
        $key = $this->spendCacheKey();
        $spent = (float) Cache::get($key, 0);
        Cache::put($key, $spent + 0.01, now()->endOfDay());
    }

    protected function spendCacheKey(): string
    {
        return 'advertiser_lead_agent.spend.' . now()->format('Y-m-d');
    }
}
