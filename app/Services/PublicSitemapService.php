<?php

namespace App\Services;

use Illuminate\Support\Facades\Schema;

class PublicSitemapService
{
    public function xml(string $name): ?string
    {
        $origin = config('public_seo.origin');
        $head = '<?xml version="1.0" encoding="UTF-8"?>';
        if ($name === 'sitemap.xml') {
            $xml = $head.'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
            foreach (['pages', 'categories', ...array_keys(config('public_seo.listings'))] as $group) {
                if (isset(config('public_seo.listings')[$group])) {
                    [$class] = config('public_seo.listings')[$group];
                    $seo = app(PublicSeoService::class);
                    $hasRows = false;
                    foreach ($seo->eligible($class)->cursor() as $row) {
                        if ($seo->genuine($row) && $seo->indexable($row)) { $hasRows = true; break; }
                    }
                    if (! $hasRows) { continue; }
                }
                $xml .= '<sitemap><loc>'.$this->escape($origin.'/sitemap-'.$group.'.xml').'</loc></sitemap>';
            }
            return $xml.'</sitemapindex>';
        }
        if (! preg_match('/^sitemap-([a-z-]+)\.xml$/', $name, $m)) {
            return null;
        }
        $group = $m[1];
        $xml = $head.'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        if ($group === 'pages') {
            $paths = ['/', ...array_map(fn ($p) => '/'.$p, array_keys(config('public_seo.hubs'))), '/jobs/vacancies', '/about/about-us', '/about/company', '/help/privacy-policy', '/help/terms-of-use', '/help/ads-policies', '/help/help', '/child-safety-standards', '/partners'];
            foreach ($paths as $path) {
                $xml .= $this->url($origin.$path);
            }
        } elseif ($group === 'categories') {
            foreach (config('public_seo.categories') as $prefix => $class) {
                if ($prefix === 'classifieds-ads') {
                    continue;
                }
                if ($prefix !== 'buy-sell') {
                    foreach (app(PublicMarketplaceService::class)->categories($prefix) as $category) {
                        $xml .= $this->url($origin.'/'.$prefix.'/category/'.rawurlencode($category['key']));
                    }
                    continue;
                }
                $model = new $class;
                $q = $class::query();
                if (Schema::hasColumn($model->getTable(), 'is_active')) {
                    $q->where('is_active', true);
                }
                foreach ($q->cursor() as $category) {
                    $xml .= $this->url($origin.'/'.$prefix.'/category/'.$category->getKey(), $category->updated_at?->toAtomString());
                }
            }
        } elseif (isset(config('public_seo.listings')[$group])) {
            [$class] = config('public_seo.listings')[$group];
            $seo = app(PublicSeoService::class);
            foreach ($seo->eligible($class)->cursor() as $row) {
                if ($seo->genuine($row) && $seo->indexable($row)) {
                    $xml .= $this->url($origin.$seo->listingPath($group, $row), $row->updated_at?->toAtomString());
                }
            }
        } else {
            return null;
        }
        return $xml.'</urlset>';
    }

    private function url(string $url, ?string $modified = null): string
    {
        return '<url><loc>'.$this->escape($url).'</loc>'.($modified ? '<lastmod>'.$this->escape($modified).'</lastmod>' : '').'</url>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
