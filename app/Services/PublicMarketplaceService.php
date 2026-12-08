<?php

namespace App\Services;

use App\Models\{Book, Property, Service, Vehicle, Job};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** The same public taxonomy used by the existing marketplace pages. */
class PublicMarketplaceService
{
    private array $taxonomy = [];

    public function categories(string $hub): array
    {
        return $this->taxonomy[$hub] ??= $this->loadCategories($hub);
    }

    private function loadCategories(string $hub): array
    {
        if ($hub === 'books') {
            $names = array_unique(array_merge(config('public_seo.book_genres'), Book::active()->whereNotNull('genre')->distinct()->pluck('genre')->all()));
            return array_values(array_map(fn ($name) => ['key' => Str::slug($name), 'name' => $name, 'value' => $name], $names));
        }
        if ($hub === 'property') {
            return collect(Property::getPropertyTypes())->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'value' => $key])->values()->all();
        }
        $class = config('public_seo.categories.'.$hub);
        if (! $class) { return []; }
        return $class::where('is_active', true)->get()->map(fn ($c) => [
            'key' => (string) ($c->slug ?: $c->getKey()), 'name' => $c->name,
            'value' => $c->getKey(), 'parent' => $c->parent_id,
        ])->all();
    }

    public function category(string $hub, string $key): ?array
    {
        if ($hub === 'services') { $key = config('public_seo.service_aliases.'.$key, $key); }
        // The existing property menu calls short-term rental "rental".
        if ($hub === 'property' && $key === 'rental') { $key = 'short_term_rental'; }
        foreach ($this->categories($hub) as $category) {
            if ($category['key'] === $key || (string) $category['value'] === $key) { return $category; }
        }
        return null;
    }

    public function browse(string $hub, ?array $category = null): string
    {
        [$class] = config('public_seo.listings.'.$hub);
        $seo = app(PublicSeoService::class);
        $q = $seo->eligible($class)->latest();
        if ($hub === 'jobs') { $q->onVacanciesPage(); }
        if ($hub === 'services') { $q->with('media'); }
        if ($category) {
            if ($hub === 'books') { $q->where('genre', $category['value']); }
            elseif ($hub === 'property') { $q->where('property_type', $category['value']); }
            else {
                $ids = [$category['value']];
                if ($hub === 'services') {
                    foreach ($this->categories($hub) as $child) {
                        if (($child['parent'] ?? null) == $category['value']) { $ids[] = $child['value']; }
                    }
                }
                $q->whereIn('category_id', $ids);
            }
        }
        $title = $category['name'] ?? config('public_seo.hubs.'.$hub);
        $html = '<main class="page-container py-6"><h1 class="text-2xl font-bold">'.e($title).'</h1>'.$this->intro($hub, $category['name'] ?? null).'<nav aria-label="Marketplace categories"><ul class="flex flex-wrap gap-4"><li><a href="/'.$hub.'">'.e(config('public_seo.hubs.'.$hub)).'</a></li>';
        foreach ($this->categories($hub) as $c) {
            if ($hub === 'services' && ($c['parent'] ?? null) != ($category['value'] ?? null)) { continue; }
            $html .= '<li><a href="/'.$hub.'/category/'.e(rawurlencode($c['key'])).'">'.e($c['name']).'</a></li>';
        }
        if ($hub === 'jobs') { $html .= '<li><a href="/jobs/vacancies">Vacancies</a></li><li><a href="/jobs/seekers">Job seekers</a></li>'; }
        $html .= '</ul></nav><section aria-label="Current adverts" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 my-6">';
        foreach ($q->limit(48)->get() as $row) {
            if (! $seo->genuine($row)) { continue; }
            $html .= '<article><h2 class="font-semibold"><a href="'.e($seo->listingPath($hub, $row)).'">'.e($row->title).'</a></h2>';
            if ($image = $seo->image($row)) {
                $html .= '<img src="'.e($image).'" alt="'.e($row->title).'" width="320" height="200" loading="lazy" decoding="async" class="w-full object-cover rounded-lg" style="aspect-ratio:8/5">';
            }
            $html .= '<p>'.e(implode(', ', array_filter([$row->city, $row->country]))).'</p></article>';
        }
        return $html.'</section>'.$this->sectionLinks().$this->trustLinks().'</main>';
    }

    /** A short factual summary for hub and category pages, so the page has real text before React loads. */
    public function intro(string $hub, ?string $categoryName = null): string
    {
        $text = (string) config('public_seo.hub_intros.'.$hub, '');
        if ($categoryName) {
            $text = 'Browse '.$categoryName.' adverts in '.config('public_seo.hubs.'.$hub, 'this section').' on Worldwide Adverts. '.$text;
        }
        return $text === '' ? '' : '<p>'.e(trim($text)).'</p>';
    }

    /** Links to every public section, so each page passes visitors and crawlers on to the others. */
    public function sectionLinks(): string
    {
        $html = '<nav aria-label="All sections"><h2>Browse Worldwide Adverts</h2><ul class="flex flex-wrap gap-4">';
        foreach (config('public_seo.hubs') as $key => $name) {
            $html .= '<li><a href="/'.e($key).'">'.e($name).'</a></li>';
        }
        return $html.'</ul></nav>';
    }

    /** Content for sections that have no list of their own to show yet: a heading, a summary and links. */
    public function hubPage(string $key): string
    {
        $title = config('public_seo.hubs.'.$key) ?? Str::headline($key);
        return '<main class="page-container py-6"><h1 class="text-2xl font-bold">'.e($title).'</h1>'.$this->intro($key).$this->sectionLinks().$this->trustLinks().'</main>';
    }

    public function description(Model $row): string
    {
        $text = trim(strip_tags((string) $row->description));
        if ($row instanceof Job) {
            foreach (['responsibilities', 'requirements', 'skills_needed', 'benefits', 'qualifications'] as $key) {
                $value = $row->$key;
                if (is_array($value)) { $value = implode('; ', $value); }
                if ($value) { $text .= "\n\n".Str::headline($key).":\n".strip_tags((string) $value); }
            }
        }
        return '<p>'.nl2br(e($text)).'</p>';
    }

    public function detail(string $hub, Model $row): string
    {
        $seo = app(PublicSeoService::class);
        $html = '<main class="page-container py-6"><nav aria-label="Marketplace"><a href="/'.$hub.'">'.e(config('public_seo.hubs.'.$hub)).'</a></nav><h1 class="text-2xl font-bold">'.e($row->title).'</h1>';
        if ($image = $seo->image($row)) {
            $previews = $row instanceof Vehicle ? app(VehicleImageVariants::class)->variants($image) : [];
            $responsive = isset($previews[480], $previews[960]) ? ' srcset="'.e($previews[480]).' 480w, '.e($previews[960]).' 960w" sizes="(max-width: 1023px) 100vw, 60vw"' : '';
            $html .= '<img src="'.e($previews[960] ?? $image).'"'.$responsive.' alt="'.e($row->title).'" width="640" height="400" fetchpriority="high" decoding="async" class="max-w-full object-contain" style="aspect-ratio:8/5">';
        }
        $html .= $this->description($row);
        $fields = $hub === 'jobs' ? ['company_name', 'work_type', 'work_mode', 'city', 'country']
            : ($hub === 'businesses-for-sale' ? ['business_name', 'business_sale_category', 'city', 'country'] : ['city', 'country', 'author_name', 'genre']);
        foreach ($fields as $field) {
            if ($row->$field) { $html .= '<p>'.e(Str::headline($field)).': '.e($row->$field).'</p>'; }
        }
        $price = $hub === 'services' ? $row->starting_price : $row->price;
        if (is_numeric($price)) { $html .= '<p>'.e($row->currency).' '.e($price).'</p>'; }
        if ($row instanceof Job) {
            $posted = $row->posted_at ?: $row->created_at;
            if ($posted) { $html .= '<p>Posted: '.e($posted->toDateString()).'</p>'; }
            if ($row->expires_at) { $html .= '<p>Closes: '.e($row->expires_at->toDateString()).'</p>'; }
            // Applications continue through the existing application flow after React loads.
        }
        return $html.$this->trustLinks().'</main>';
    }

    public function schemas(string $hub, Model $row, array $data): array
    {
        $seo = app(PublicSeoService::class);
        if (! $seo->genuine($row) || $this->seededJob($row)) { return []; }
        if ($row instanceof Job) {
            $posted = $row->posted_at ?: $row->created_at;
            // Do not invent location, employer, application route or dates for incomplete ads.
            if (! $posted || $posted->isFuture() || ! $row->company_name || ! $row->country || ! $row->city
                || ! $row->description || (! $row->application_email && ! $row->application_link)
                || $row->is_remote || $row->remote_available || $row->work_mode === 'remote') { return []; }
            $schema = ['@context' => 'https://schema.org', '@type' => 'JobPosting',
                'title' => $row->title, 'description' => $this->description($row), 'url' => $data['canonical'],
                'datePosted' => $posted->toAtomString(),
                'hiringOrganization' => ['@type' => 'Organization', 'name' => $row->company_name],
                'jobLocation' => ['@type' => 'Place', 'address' => ['@type' => 'PostalAddress', 'addressLocality' => $row->city, 'addressCountry' => $row->country]],
            ];
            if ($row->expires_at) { $schema['validThrough'] = $row->expires_at->toAtomString(); }
            return [$schema];
        }
        if (in_array($hub, ['vehicles', 'books'], true) && is_numeric($row->price) && $row->price >= 0 && preg_match('/^[A-Z]{3}$/', (string) $row->currency) && $seo->image($row)) {
            // Rental vehicles and courses are not physical product offers.
            if (($row instanceof Vehicle && ($row->advert_type !== 'sale' || $row->price_type !== 'fixed')) || ($row instanceof Book && $row->content_kind !== 'book')) { return []; }
            return [['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $row->title,
                'description' => $data['description'], 'image' => $data['image'], 'url' => $data['canonical'],
                'offers' => ['@type' => 'Offer', 'url' => $data['canonical'], 'price' => (string) $row->price,
                    'priceCurrency' => $row->currency, 'availability' => 'https://schema.org/InStock']]];
        }
        return [];
    }

    private function seededJob(Model $row): bool
    {
        return $row instanceof Job && preg_match('/^(?:senior-frontend-developer|product-manager-marketplace|customer-success-lead|ux-designer|b2b-sales-executive|operations-coordinator)-c/', (string) $row->slug);
    }

    public function trustLinks(): string
    {
        return '<nav aria-label="Help and safety" class="flex flex-wrap gap-4 py-4"><a href="/about/about-us#contact">Contact</a><a href="/help/ads-policies">Ads safety</a><a href="/help/privacy-policy">Privacy</a><a href="/help/terms-of-use">Terms</a><a href="/help/help">Help and reporting</a></nav>';
    }
}
