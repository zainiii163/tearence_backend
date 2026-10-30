<?php

namespace App\Services;

use App\Models\BuySellCategory;

/**
 * Turns a short free-text brief ("iPhone 13, like new, 450 pounds, Manchester") into a
 * Buy & Sell advert draft. Rule based on purpose: it needs no AI key, never invents
 * facts, and anything it cannot find is reported back in "missing" so the member fills it in
 * while reviewing the form.
 */
class AdvertDraftService
{
    private const CURRENCIES = [
        '£' => 'GBP', 'gbp' => 'GBP', 'pound' => 'GBP', 'pounds' => 'GBP',
        '$' => 'USD', 'usd' => 'USD', 'dollar' => 'USD', 'dollars' => 'USD',
        '€' => 'EUR', 'eur' => 'EUR', 'euro' => 'EUR', 'euros' => 'EUR',
        'cad' => 'CAD', 'aud' => 'AUD',
    ];

    private const COUNTRIES = [
        'united kingdom' => 'United Kingdom', 'uk' => 'United Kingdom', 'england' => 'United Kingdom',
        'scotland' => 'United Kingdom', 'wales' => 'United Kingdom',
        'united states' => 'United States', 'usa' => 'United States', 'us' => 'United States',
        'canada' => 'Canada', 'australia' => 'Australia', 'ireland' => 'Ireland', 'nigeria' => 'Nigeria',
        'ghana' => 'Ghana', 'kenya' => 'Kenya', 'south africa' => 'South Africa', 'india' => 'India',
        'pakistan' => 'Pakistan', 'bangladesh' => 'Bangladesh', 'indonesia' => 'Indonesia',
        'germany' => 'Germany', 'france' => 'France', 'spain' => 'Spain', 'italy' => 'Italy',
        'uae' => 'United Arab Emirates', 'dubai' => 'United Arab Emirates',
    ];

    private const CITIES = [
        'london' => 'United Kingdom', 'manchester' => 'United Kingdom', 'birmingham' => 'United Kingdom',
        'leeds' => 'United Kingdom', 'liverpool' => 'United Kingdom', 'glasgow' => 'United Kingdom',
        'bristol' => 'United Kingdom', 'sheffield' => 'United Kingdom', 'edinburgh' => 'United Kingdom',
        'new york' => 'United States', 'los angeles' => 'United States', 'chicago' => 'United States',
        'houston' => 'United States', 'toronto' => 'Canada', 'vancouver' => 'Canada',
        'sydney' => 'Australia', 'melbourne' => 'Australia', 'dublin' => 'Ireland',
        'lagos' => 'Nigeria', 'abuja' => 'Nigeria', 'accra' => 'Ghana', 'nairobi' => 'Kenya',
        'johannesburg' => 'South Africa', 'cape town' => 'South Africa', 'mumbai' => 'India',
        'delhi' => 'India', 'karachi' => 'Pakistan', 'dhaka' => 'Bangladesh', 'jakarta' => 'Indonesia',
        'paris' => 'France', 'berlin' => 'Germany', 'madrid' => 'Spain', 'rome' => 'Italy',
        'dubai' => 'United Arab Emirates',
    ];

    /** category slug => keywords that point to it (most specific first matters little, score decides). */
    private const KEYWORDS = [
        'smartphones' => ['iphone', 'samsung galaxy', 'pixel', 'smartphone', 'mobile phone', 'android phone'],
        'laptops' => ['laptop', 'macbook', 'notebook', 'thinkpad', 'chromebook'],
        'tablets' => ['ipad', 'tablet'],
        'gaming-consoles' => ['playstation', 'ps5', 'ps4', 'xbox', 'nintendo', 'switch console'],
        'cameras' => ['camera', 'dslr', 'canon', 'nikon', 'gopro'],
        'audio-headphones' => ['headphones', 'earbuds', 'airpods', 'speaker', 'soundbar'],
        'tvs-home-theater' => ['television', ' tv ', 'smart tv', 'projector'],
        'cars' => ['car ', 'sedan', 'hatchback', 'suv', 'toyota', 'honda', 'ford ', 'bmw', 'mercedes', 'audi', 'mileage'],
        'motorcycles' => ['motorbike', 'motorcycle', 'scooter'],
        'trucks-vans' => ['truck', 'pickup', ' van '],
        'parts-accessories' => ['car part', 'spare part', 'tyres', 'alloy wheels'],
        'furniture' => ['sofa', 'couch', 'table', 'chair', 'wardrobe', 'bed frame', 'desk', 'bookshelf'],
        'appliances' => ['fridge', 'freezer', 'washing machine', 'microwave', 'dishwasher', 'oven', 'cooker'],
        'kitchen-dining' => ['kitchen', 'cutlery', 'cookware', 'dinner set'],
        'home-decor' => ['rug', 'lamp', 'curtain', 'mirror', 'ornament'],
        'garden-outdoor' => ['garden', 'patio', 'bbq', 'lawn'],
        'mens-clothing' => ['mens ', "men's", 'suit', 'jacket', 'jeans'],
        'womens-clothing' => ['womens ', "women's", 'dress', 'handbag dress'],
        'shoes' => ['shoes', 'trainers', 'sneakers', 'boots', 'heels'],
        'jewelry-watches' => ['ring', 'necklace', 'bracelet', 'rolex', 'watch'],
        'bags-accessories' => ['handbag', 'backpack', 'wallet', 'luggage'],
        'fitness-equipment' => ['treadmill', 'dumbbell', 'weights', 'exercise bike', 'gym'],
        'cycling' => ['bicycle', 'bike', 'mountain bike', 'cycling'],
        'musical-instruments' => ['guitar', 'piano', 'keyboard', 'drum', 'violin'],
        'books' => ['book', 'novel', 'textbook'],
        'video-games' => ['video game', 'ps5 game', 'xbox game'],
        'toys-games' => ['toy', 'lego', 'board game', 'puzzle'],
        'baby-gear' => ['baby', 'cot', 'high chair'],
        'strollers-car-seats' => ['pram', 'stroller', 'car seat'],
        'power-tools' => ['drill', 'power tool', 'chainsaw', 'sander'],
        'hand-tools' => ['hammer', 'spanner', 'toolbox'],
        'office-equipment' => ['printer', 'office chair', 'shredder'],
        'dogs' => ['puppy', 'dog '],
        'cats' => ['kitten', 'cat '],
        'pet-supplies' => ['pet food', 'cage', 'leash'],
        'antiques' => ['antique', 'vintage'],
        'art' => ['painting', 'artwork', 'sculpture'],
        'home-services' => ['cleaning service', 'plumber', 'electrician', 'handyman'],
        'tutoring-lessons' => ['tutor', 'lessons'],
    ];

    /** Types of listings this draft cannot fill; they have their own forms. */
    private const OTHER_VERTICALS = [
        'jobs' => ['/\b(hiring|vacancy|we are recruiting|job opening|apply now)\b/i', 'Jobs', '/jobs?postForm=true'],
        'property' => ['/\b(to let|for rent|bedroom|flat|apartment|house for sale|landlord)\b/i', 'Property', '/property?postForm=true'],
        'events' => ['/\b(event tickets|concert|conference|festival|venue hire)\b/i', 'Events', '/events-venues/post'],
    ];

    public function draft(string $brief): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $brief));
        $lower = mb_strtolower(' '.$text.' ');

        foreach (self::OTHER_VERTICALS as $key => [$pattern, $label, $route]) {
            if (preg_match($pattern, $text) && ! $this->looksLikeItemSale($lower)) {
                return [
                    'supported' => false,
                    'vertical' => $key,
                    'route' => $route,
                    'message' => "This sounds like a {$label} post. Open the {$label} form to post it; I can fill Buy & Sell adverts for items you want to sell.",
                ];
            }
        }

        [$price, $currency] = $this->price($text);
        $itemType = $this->itemType($lower);
        [$city, $country] = $this->location($text, $lower);
        [$categoryId, $subId, $categoryName] = $this->category($lower);
        $condition = $this->condition($lower);

        $fields = [
            'itemType' => $itemType,
            'title' => $this->title($text),
            'description' => $this->description($text, $condition, $city, $country),
            'condition' => $condition,
            'price' => $itemType === 'give_away' ? 0 : $price,
            'currency' => $currency ?? 'USD',
            'negotiable' => (bool) preg_match('/negotiable|\bo\.?n\.?o\b|or nearest offer|best offer/i', $text),
            'category_id' => $categoryId,
            'subcategory_id' => $subId,
            'city' => $city,
            'country' => $country,
            'location' => $city,
            'seller_email' => $this->first('/[\w.+-]+@[\w-]+\.[\w.-]+/', $text),
            'sellerPhone' => $this->first('/(?<!\d)(\+?\d[\d\s().-]{8,16}\d)(?!\d)/', $text),
            'color' => $this->color($lower),
        ];

        $missing = [];
        if ($itemType !== 'give_away' && empty($fields['price'])) {
            $missing[] = 'price';
        }
        if (! $city && ! $country) {
            $missing[] = 'location';
        } elseif (! $country) {
            $missing[] = 'country';
        }
        if (! $fields['category_id']) {
            $missing[] = 'category';
        }
        if (! $fields['condition']) {
            $missing[] = 'condition';
        }

        return [
            'supported' => true,
            'vertical' => 'buy-sell',
            'route' => '/buy-sell?postForm=true',
            'fields' => array_filter($fields, fn ($v) => $v !== null && $v !== ''),
            'category_name' => $categoryName,
            'missing' => $missing,
        ];
    }

    private function looksLikeItemSale(string $lower): bool
    {
        return (bool) preg_match('/\b(selling|for sale|i want to sell|price)\b/', $lower)
            && ! preg_match('/\b(hiring|vacancy|to let|for rent)\b/', $lower);
    }

    private function price(string $text): array
    {
        $currency = null;
        $amount = null;

        if (preg_match('/(£|\$|€)\s?(\d[\d,]*(?:\.\d{1,2})?)\s?(k)?/iu', $text, $m)) {
            $currency = self::CURRENCIES[$m[1]];
            $amount = $m[2].(! empty($m[3]) ? 'k' : '');
        } elseif (preg_match('/(\d[\d,]*(?:\.\d{1,2})?)\s?(k)?\s?(gbp|usd|eur|cad|aud|pounds?|dollars?|euros?)\b/i', $text, $m)) {
            $currency = self::CURRENCIES[strtolower($m[3])];
            $amount = $m[1].(! empty($m[2]) ? 'k' : '');
        } elseif (preg_match('/\b(gbp|usd|eur|cad|aud)\s?(\d[\d,]*(?:\.\d{1,2})?)/i', $text, $m)) {
            $currency = self::CURRENCIES[strtolower($m[1])];
            $amount = $m[2];
        } elseif (preg_match('/\b(?:price[d]?(?: is| at)?|asking|for|only)\s*:?\s*(\d[\d,]*(?:\.\d{1,2})?)\s?(k)?\b/i', $text, $m)) {
            $amount = $m[1].(! empty($m[2]) ? 'k' : '');
        }

        if ($amount === null) {
            return [null, $currency];
        }

        $multiplier = str_ends_with($amount, 'k') ? 1000 : 1;
        $value = (float) str_replace(',', '', rtrim($amount, 'k')) * $multiplier;

        return [$value > 0 && $value <= 999999.99 ? $value : null, $currency];
    }

    private function itemType(string $lower): string
    {
        if (preg_match('/\b(give ?away|giving away|free to collect|free to a good home)\b/', $lower)) {
            return 'give_away';
        }
        if (preg_match('/\b(swap|exchange|trade for)\b/', $lower)) {
            return 'for_swap';
        }

        return 'for_sale';
    }

    private function condition(string $lower): ?string
    {
        return match (true) {
            (bool) preg_match('/brand new|\bnew\b|unused|sealed/', $lower) && ! preg_match('/like new/', $lower) => 'new',
            (bool) preg_match('/like new|as new|barely used|hardly used/', $lower) => 'like_new',
            (bool) preg_match('/excellent|mint/', $lower) => 'excellent',
            (bool) preg_match('/\bgood\b|well kept|used|second ?hand/', $lower) => 'good',
            (bool) preg_match('/\bfair\b|some wear|scratches/', $lower) => 'fair',
            (bool) preg_match('/poor|damaged|for parts|broken/', $lower) => 'poor',
            default => null,
        };
    }

    private function location(string $text, string $lower): array
    {
        $city = null;
        $country = null;

        foreach (self::CITIES as $name => $c) {
            if (preg_match('/\b'.preg_quote($name, '/').'\b/', $lower)) {
                $city = ucwords($name);
                $country = $c;
                break;
            }
        }

        foreach (self::COUNTRIES as $name => $c) {
            if (preg_match('/\b'.preg_quote($name, '/').'\b/', $lower)) {
                $country = $country ?? $c;
                if (! $city && ! in_array($name, ['dubai'], true)) {
                    $city = null;
                }
                break;
            }
        }

        if (! $city && preg_match('/(?:\bin|\bnear|\bbased in|location:?)\s+([A-Z][\p{L}\'-]+(?:\s[A-Z][\p{L}\'-]+)?)/u', $text, $m)) {
            $guess = trim($m[1]);
            if (! isset(self::COUNTRIES[mb_strtolower($guess)])) {
                $city = $guess;
            }
        }

        return [$city, $country];
    }

    /** @return array{0:?string,1:?string,2:?string} category id, subcategory id (leaf), leaf name */
    private function category(string $lower): array
    {
        $best = null;
        $bestScore = 0;

        foreach (self::KEYWORDS as $slug => $words) {
            $score = 0;
            foreach ($words as $w) {
                if (str_contains($lower, mb_strtolower($w))) {
                    $score += strlen(trim($w));
                }
            }
            if ($score > $bestScore) {
                $best = $slug;
                $bestScore = $score;
            }
        }

        if (! $best) {
            return [null, null, null];
        }

        $leaf = BuySellCategory::where('slug', $best)->first();
        if (! $leaf) {
            return [null, null, null];
        }

        return [$leaf->parent_id ?: $leaf->id, $leaf->parent_id ? $leaf->id : null, $leaf->name];
    }

    private function title(string $text): string
    {
        $t = preg_replace('/^(hi[, ]*|hello[, ]*)?(i\'?m|i am|we are|i want to|i would like to|i\'d like to|please)?\s*(selling|sell|for sale|post|advertise|giving away|swapping)\s*(a|an|my|the|some)?\s*/i', '', $text);
        $t = preg_split('/[,.;\n]| for [£$€\d]| priced| price | in [A-Z]| located | asking /u', $t)[0] ?? $t;
        $t = trim($t, " -–:");
        if ($t === '') {
            $t = $text;
        }

        // keep brand spellings such as "iPhone" as typed
        $first = preg_match('/^\p{Ll}\p{Lu}/u', $t) ? mb_substr($t, 0, 1) : mb_strtoupper(mb_substr($t, 0, 1));

        return mb_substr($first.mb_substr($t, 1), 0, 100);
    }

    private function description(string $text, ?string $condition, ?string $city, ?string $country): string
    {
        $parts = [rtrim($text, '. ').'.'];
        $labels = [
            'new' => 'Brand new', 'like_new' => 'Like new', 'excellent' => 'Excellent condition',
            'good' => 'Good condition', 'fair' => 'Fair condition', 'poor' => 'Poor condition',
        ];
        if ($condition && isset($labels[$condition])) {
            $parts[] = 'Condition: '.$labels[$condition].'.';
        }
        $where = trim(implode(', ', array_filter([$city, $country])));
        if ($where !== '') {
            $parts[] = 'Location: '.$where.'.';
        }
        $parts[] = 'Message me for more photos or to arrange viewing.';

        return implode(' ', $parts);
    }

    private function color(string $lower): ?string
    {
        foreach (['black', 'white', 'silver', 'grey', 'gray', 'blue', 'red', 'green', 'gold', 'pink', 'brown', 'yellow', 'purple', 'orange'] as $c) {
            if (preg_match('/\b'.$c.'\b/', $lower)) {
                return ucfirst($c);
            }
        }

        return null;
    }

    private function first(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $m) ? trim($m[1] ?? $m[0]) : null;
    }
}
