<?php

namespace App\Services;

class PublicSeoRenderer
{
    public const FIELDS = [
        'description' => ['name', 'description'], 'robots' => ['name', 'robots'],
        'og:title' => ['property', 'og:title'], 'og:description' => ['property', 'og:description'],
        'og:url' => ['property', 'og:url'], 'og:image' => ['property', 'og:image'],
        'twitter:title' => ['name', 'twitter:title'], 'twitter:description' => ['name', 'twitter:description'],
        'twitter:url' => ['name', 'twitter:url'], 'twitter:image' => ['name', 'twitter:image'],
    ];

    public function render(string $template, array $data, ?string $assetDirectory = null): string
    {
        // Home is byte-for-byte unchanged, including its metadata and existing schema.
        if ($data['path'] === '/') {
            return $template;
        }
        $baseline = $this->baseline($template);
        // Keep page styling intact while taking optional fonts and the small cookie stylesheet out of the critical path.
        $template = preg_replace_callback("~<link\\b(?=[^>]*\\brel=[\"']stylesheet[\"'])(?=[^>]*\\bhref=[\"']https://fonts\\.googleapis\\.com/)[^>]*>~i", function ($m) {
            $preload = preg_replace("~rel=[\"']stylesheet[\"']~i", 'rel="preload" as="style" onload="this.onload=null;this.rel=\'stylesheet\'"', $m[0]);
            return $preload.'<noscript>'.$m[0].'</noscript>';
        }, $template);
        if ($assetDirectory && is_file($assetDirectory.'/cookies.css')) {
            $css = file_get_contents($assetDirectory.'/cookies.css');
            $template = preg_replace_callback("~<link\\b(?=[^>]*\\brel=[\"']stylesheet[\"'])(?=[^>]*\\bhref=[\"'][^\"']*/cookies\\.css[\"'])[^>]*>~i", fn () => '<style data-public-cookie-style>'.$css.'</style>', $template);
        }

        $html = preg_replace_callback('~<title>.*?</title>~si', fn () => '<title>'.e($data['title']).'</title>', $template);
        $html = preg_replace('~<link\b(?=[^>]*\brel=["\']canonical["\'])[^>]*>~i', '', $html);
        $html = preg_replace('~<meta\b(?=[^>]*\bname=["\']keywords["\'])[^>]*>~i', '', $html);
        // The template's old office address/contact URL is not verified. Keep it only on the excluded homepage.
        $html = preg_replace_callback("~<script\\b[^>]*type=[\"']application/ld\\+json[\"'][^>]*>(.*?)</script>~si", function ($m) {
            $schema = json_decode($m[1], true);
            return in_array($schema['@type'] ?? '', ['Organization', 'LocalBusiness'], true) ? '' : $m[0];
        }, $html);
        $head = '<link rel="canonical" href="'.e($data['canonical']).'">';
        if (preg_match('~^/vehicles/[^/]+$~', $data['path'])) {
            $previews = app(VehicleImageVariants::class)->variants($data['image']);
            if (isset($previews[480], $previews[960])) {
                $head .= '<link rel="preload" as="image" href="'.e($previews[960]).'" imagesrcset="'.e($previews[480]).' 480w, '.e($previews[960]).' 960w" imagesizes="(max-width: 1023px) 100vw, 60vw" fetchpriority="high">';
            }
        }
        foreach (self::FIELDS as $key => [$attr, $name]) {
            $pattern = '~<meta\b(?=[^>]*\b'.$attr.'=["\']'.preg_quote($name, '~').'["\'])[^>]*>~i';
            $html = preg_replace($pattern, '', $html);
            $field = str_ends_with($key, 'title') ? 'title' : (str_ends_with($key, 'description') ? 'description' : (str_ends_with($key, 'url') ? 'canonical' : (str_ends_with($key, 'image') ? 'image' : $key)));
            $head .= '<meta '.$attr.'="'.e($name).'" content="'.e($data[$field]).'">';
        }
        foreach ($data['schemas'] as $schema) {
            $head .= '<script type="application/ld+json" data-public-seo="true">'.$this->json($schema).'</script>';
        }
        $head .= '<script type="application/json" id="seo-home-baseline">'.$this->json($baseline).'</script>';
        $initial = $data;
        unset($initial['content']);
        $head .= '<script type="application/json" id="seo-initial">'.$this->json($initial).'</script>';
        $html = str_ireplace('</head>', $head.'</head>', $html);
        // This is the same public content for people and crawlers. React replaces it normally on startup.
        $content = $data['content'];
        // The home page ships its own summary inside the root element; other pages swap it for their own content.
        $html = preg_replace('~<main id="home-seo">.*?</main>~s', '', $html);
        return preg_replace_callback('~<div\s+id=["\']root["\']\s*>\s*</div>~i', fn () => '<div id="root">'.$content.'</div>', $html);
    }

    public function baseline(string $template): array
    {
        preg_match('~<title>(.*?)</title>~si', $template, $m);
        $result = ['title' => html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        preg_match('~<link\b(?=[^>]*rel=["\']canonical["\'])[^>]*href=["\']([^"\']*)~i', $template, $m);
        $result['canonical'] = $m[1] ?? config('public_seo.origin').'/';
        foreach (self::FIELDS as $key => [$attr, $name]) {
            preg_match('~<meta\b(?=[^>]*'.$attr.'=["\']'.preg_quote($name, '~').'["\'])[^>]*content=["\']([^"\']*)~i', $template, $m);
            $result[$key] = html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        preg_match('~<meta\b(?=[^>]*name=["\']keywords["\'])[^>]*content=["\']([^"\']*)~i', $template, $m);
        preg_match_all("~<script\\b[^>]*type=[\"']application/ld\\+json[\"'][^>]*>(.*?)</script>~si", $template, $scripts);
        $result['businessSchemas'] = array_values(array_filter(array_map(fn ($json) => json_decode($json, true), $scripts[1]), fn ($schema) => in_array($schema['@type'] ?? '', ['Organization', 'LocalBusiness'], true)));
        $result['keywords'] = html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $result;
    }

    public function json(array $value): string
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
