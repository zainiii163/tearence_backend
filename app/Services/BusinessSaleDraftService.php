<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Helps someone selling a business fill the form. They give a website address and/or a few notes;
 * this reads the public website (title, description, address clues) and the notes (price, years,
 * country) and returns what it found. It never invents facts: anything it cannot find is listed
 * in "missing" so the seller completes it while reviewing the form. It needs no AI key.
 */
class BusinessSaleDraftService
{
    private const ONLINE_WORDS = ['website', 'ecommerce', 'e-commerce', 'online store', 'shopify', 'saas', 'app ', 'blog', 'ebook', 'dropshipping', 'subscription', 'domain', 'amazon fba', 'youtube'];

    private const PHYSICAL_WORDS = ['shop', 'restaurant', 'cafe', 'café', 'takeaway', 'garage', 'salon', 'barber', 'hotel', 'pub ', 'bar ', 'gym', 'warehouse', 'factory', 'farm', 'store', 'franchise', 'pharmacy', 'bakery', 'nursery', 'care home'];

    public function __construct(private readonly AdvertDraftService $items)
    {
    }

    public function draft(?string $website, ?string $notes): array
    {
        $fields = [];
        $source = [];
        $notes = trim((string) $notes);
        $site = ['title' => null, 'description' => null, 'text' => ''];

        if ($website) {
            $url = $this->safeUrl($website);
            if ($url) {
                $site = $this->readWebsite($url);
                $fields['website'] = $url;
                if ($site['title'] || $site['description']) {
                    $source[] = 'website';
                }
            }
        }

        if ($notes !== '') {
            $source[] = 'notes';
        }

        $text = trim($notes.' '.($site['description'] ?? '').' '.($site['title'] ?? ''));
        $lower = mb_strtolower($text);

        if ($site['title'] || $notes !== '') {
            $fields['title'] = $this->title($site['title'], $notes);
        }

        $description = trim(implode("\n\n", array_filter([$site['description'], $notes])));
        if ($description !== '') {
            $fields['description'] = mb_substr($description, 0, 1500);
        }

        // Price, currency, country and city: same readers the Buy & Sell helper uses
        $draft = $this->items->draft($text !== '' ? $text : 'x');
        $found = $draft['fields'] ?? [];
        foreach (['price' => 'price', 'currency' => 'currency', 'country' => 'country', 'city' => 'city'] as $from => $to) {
            if (! empty($found[$from])) {
                $fields[$to] = $found[$from];
            }
        }

        $type = $this->saleType($lower, (bool) $website);
        if ($type) {
            $fields['business_sale_type'] = $type;
        }

        if (preg_match('/(\d{1,2})\s*\+?\s*(?:years?|yrs?)\s*(?:trading|old|in business|established|running)?/i', $text, $m)) {
            $fields['years_trading'] = (int) $m[1];
        }
        if (preg_match('/(?:annual\s+)?(?:revenue|turnover|sales)\D{0,12}([£$€]?\s?[\d,\.]+\s?[kKmM]?)/i', $text, $m)) {
            $fields['annual_revenue'] = trim($m[1]);
        }
        if (preg_match('/(?:annual\s+)?(?:net\s+)?profit\D{0,12}([£$€]?\s?[\d,\.]+\s?[kKmM]?)/i', $text, $m)) {
            $fields['annual_profit'] = trim($m[1]);
        }
        if (preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $site['text'] ?? '', $m)) {
            $fields['email'] = $m[0];
        }

        $wanted = ['title', 'description', 'business_sale_type', 'price', 'country', 'city', 'years_trading', 'annual_revenue', 'annual_profit'];
        $missing = array_values(array_filter($wanted, fn ($k) => empty($fields[$k])));

        return [
            'fields' => $fields,
            'missing' => $missing,
            'source' => $source,
            'message' => empty($source)
                ? 'I could not read anything. Add a few notes about the business, or check the website address.'
                : 'Check everything below. Anything I could not find is left blank for you to fill in.',
        ];
    }

    private function saleType(string $lower, bool $hasWebsite): ?string
    {
        $online = collect(self::ONLINE_WORDS)->filter(fn ($w) => str_contains($lower, $w))->count();
        $physical = collect(self::PHYSICAL_WORDS)->filter(fn ($w) => str_contains($lower, $w))->count();
        if ($online === 0 && $physical === 0) {
            return null;
        }

        return $online > $physical ? 'online' : 'physical';
    }

    private function title(?string $siteTitle, string $notes): string
    {
        $title = trim((string) $siteTitle);
        if ($title !== '') {
            return mb_substr(trim(preg_split('/\s[|\-–—]\s/u', $title)[0] ?? $title), 0, 120);
        }
        $first = trim(preg_split('/[\.\n]/', $notes)[0] ?? '');

        return mb_substr($first, 0, 120);
    }

    /** Only public http(s) websites, never internal addresses. */
    public function safeUrl(string $input): ?string
    {
        $url = trim($input);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        $host = $parts['host'] ?? null;
        if (! $host || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips) {
            return null;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        return $url;
    }

    private function readWebsite(string $url): array
    {
        try {
            $response = Http::timeout(6)->withHeaders(['User-Agent' => 'WWA-ListingHelper/1.0'])->withOptions(['allow_redirects' => false])->get($url);
            if (! $response->ok()) {
                return ['title' => null, 'description' => null, 'text' => ''];
            }
            $html = mb_substr((string) $response->body(), 0, 300000);
        } catch (\Throwable $e) {
            return ['title' => null, 'description' => null, 'text' => ''];
        }

        $meta = function (string $name) use ($html) {
            if (preg_match('/<meta[^>]+(?:name|property)=["\']'.preg_quote($name, '/').'["\'][^>]*content=["\']([^"\']*)["\']/i', $html, $m)
                || preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]*(?:name|property)=["\']'.preg_quote($name, '/').'["\']/i', $html, $m)) {
                return html_entity_decode(trim($m[1]));
            }

            return null;
        };

        $title = $meta('og:title') ?: (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) ? html_entity_decode(trim(strip_tags($m[1]))) : null);
        $description = $meta('og:description') ?: $meta('description');
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $html))));

        return ['title' => $title ?: null, 'description' => $description ?: null, 'text' => mb_substr($text, 0, 4000)];
    }
}
