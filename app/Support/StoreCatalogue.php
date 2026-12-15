<?php

namespace App\Support;

/**
 * Category data for online stores and a keyword-based suggester.
 * Data lives in config/store_catalogue.php.
 */
class StoreCatalogue
{
    public static function all(): array
    {
        return config('store_catalogue', []);
    }

    /** Category tree for the API: slug, name, type and sub-categories (no keywords). */
    public static function tree(): array
    {
        $rows = [];
        foreach (self::all() as $slug => $cat) {
            $rows[] = [
                'slug' => $slug,
                'name' => $cat['name'],
                'type' => $cat['type'] ?? 'product',
                'subcategories' => collect($cat['subcategories'] ?? [])
                    ->map(fn ($sub, $subSlug) => ['slug' => $subSlug, 'name' => $sub['name']])
                    ->values()->all(),
            ];
        }

        return $rows;
    }

    public static function exists(?string $slug): bool
    {
        return $slug !== null && array_key_exists($slug, self::all());
    }

    /**
     * Suggest categories for free text such as a store name, description or product title.
     * Words in the title count more than words in the description.
     *
     * @return list<array{category:string,name:string,subcategory:?string,subcategory_name:?string,type:string,score:int}>
     */
    public static function suggest(string $title, string $description = '', int $limit = 3): array
    {
        $titleText = self::normalise($title);
        $bodyText = self::normalise($description);
        if ($titleText === '' && $bodyText === '') {
            return [];
        }

        $results = [];
        foreach (self::all() as $slug => $cat) {
            if ($slug === 'other') {
                continue;
            }
            $score = self::score($cat['keywords'] ?? [], $titleText, $bodyText);
            $bestSub = null;
            $bestSubScore = 0;
            foreach ($cat['subcategories'] ?? [] as $subSlug => $sub) {
                $subScore = self::score($sub['keywords'] ?? [], $titleText, $bodyText);
                if ($subScore > $bestSubScore) {
                    $bestSub = $subSlug;
                    $bestSubScore = $subScore;
                }
            }
            $score += $bestSubScore;
            if ($score > 0) {
                $results[] = [
                    'category' => $slug,
                    'name' => $cat['name'],
                    'subcategory' => $bestSub,
                    'subcategory_name' => $bestSub ? $cat['subcategories'][$bestSub]['name'] : null,
                    'type' => $cat['type'] ?? 'product',
                    'score' => $score,
                ];
            }
        }

        usort($results, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['category'], $b['category']));

        return array_slice($results, 0, $limit);
    }

    /** The single best category, or null when nothing matches clearly (score of 3 or more). */
    public static function best(string $title, string $description = ''): ?array
    {
        $top = self::suggest($title, $description, 1)[0] ?? null;

        return $top && $top['score'] >= 3 ? $top : null;
    }

    private static function score(array $keywords, string $title, string $body): int
    {
        $score = 0;
        foreach ($keywords as $keyword) {
            if (self::has($title, $keyword)) {
                $score += 3;
            } elseif (self::has($body, $keyword)) {
                $score += 1;
            }
        }

        return $score;
    }

    private static function has(string $text, string $keyword): bool
    {
        if ($text === '') {
            return false;
        }
        $haystack = ' '.$text.' ';
        // Match the word, or its simple plural (photo / photos, box / boxes)
        foreach ([$keyword, $keyword.'s', $keyword.'es'] as $form) {
            if (str_contains($haystack, ' '.$form.' ')) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', (string) $text));
    }
}
