<?php

namespace App\Services;

use App\Models\BuySellAdvert;
use App\Models\BuySellCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Public marketplace HTML and metadata. No customer/session data. */
class PublicSeoService
{
    public function describe(string $path, array $query = []): array
    {
        $path = '/'.trim(rawurldecode(parse_url($path, PHP_URL_PATH) ?: '/'), '/');
        $origin = config('public_seo.origin');
        $parts = explode('/', trim($path, '/'));
        $hub = $parts[0] ?? '';
        $hubs = config('public_seo.hubs');
        $name = $hubs[$hub] ?? Str::headline(str_replace(['/', '-'], ' ', trim($path, '/')));
        $private = preg_match('~^/(?:admin|dashboard|account|my-|Login|login|register|signin|signup|post|checkout|payment|messages|kyc|verify|reset|forgot|visas-scholarships)(?:/|-|$)~i', $path)
            || preg_match('~/(?:templates|calculators|post|edit|apply)(?:/|$)~', $path);
        $filtered = count(array_diff(array_keys($query), ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid'])) > 0;
        $data = [
            'path' => $path, 'canonical' => $origin.$path,
            'title' => $this->short($name.' | Worldwide Adverts', 70),
            'description' => $this->short('Browse '.$name.' on Worldwide Adverts. Find current adverts and view their details.', 155),
            'image' => $origin.'/img/brand/og-image.jpg?v=3',
            'robots' => $private || $filtered ? 'noindex, follow' : 'index, follow',
            'status' => 200, 'schemas' => [], 'content' => '',
        ];
        // Resolve old public URLs before the generic React fallback can turn them into soft 404s.
        $aliases = [
            '/index.php' => '/',
            '/home.htm' => '/',
            '/category/resorts-travel' => '/resorts-travel',
            '/help/laws-regulations' => '/help/ads-policies',
        ];
        if (isset($aliases[$path])) {
            $target = $aliases[$path];
            return array_replace($data, ['status' => 301, 'canonical' => $origin.$target, 'redirect' => $target]);
        }
        if (in_array($hub, ['ads-detail', 'listing'], true)) {
            $key = $hub === 'ads-detail' && count($parts) === 2 ? $parts[1]
                : ($hub === 'listing' && count($parts) === 3 && $parts[1] === 'index' ? $parts[2] : null);
            $row = $key ? $this->eligible(\App\Models\Listing::class)->approved()->where('slug', $key)
                ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()))->first() : null;
            if (! $row || ! $this->genuine($row)) {
                return $this->missing($data);
            }
            $target = '/ads-detail/'.rawurlencode($row->slug);
            $data = array_replace($data, [
                'canonical' => $origin.$target,
                'title' => $this->short($row->title.' | Worldwide Adverts', 70),
                'description' => $this->short($row->description ?: $row->title, 155),
            ]);
            if ($hub === 'listing') {
                return array_replace($data, ['status' => 301, 'redirect' => $target]);
            }
            $data['content'] = '<main><h1>'.e($row->title).'</h1><p>'.e(strip_tags((string) $row->description)).'</p></main>';
            return $data;
        }
        if ($hub === 'category' && count($parts) === 2) {
            $category = \App\Models\Category::where('slug', $parts[1])->first();
            if (! $category) { return $this->missing($data); }
            return array_replace($data, [
                'title' => $this->short($category->name.' | Worldwide Adverts', 70),
                'description' => $this->short('Browse '.$category->name.' adverts on Worldwide Adverts. Find current adverts and view their details.', 155),
                'content' => $this->infoContent($category->name, 'Browse '.$category->name.' adverts on Worldwide Adverts and open any section to see current adverts.'),
            ]);
        }
        if ($path === '/' || $private) {
            return $data;
        }
        if (isset($hubs[$hub])) {
            $data['schemas'][] = $this->breadcrumbs([[$hubs[$hub], '/'.$hub]]);
        }
        if (($hub === 'item' && count($parts) !== 2) || (in_array($hub, ['buy-sell', 'classifieds-ads'], true) && count($parts) > 1 && (($parts[1] ?? '') !== 'category' || count($parts) !== 3))) {
            return $this->missing($data);
        }
        $market = app(PublicMarketplaceService::class);
        if (in_array($hub, ['jobs', 'property', 'vehicles', 'services', 'books', 'businesses-for-sale'], true)
            && (count($parts) === 1 || ($hub === 'jobs' && $path === '/jobs/vacancies'))) {
            $data['content'] = $filtered ? '' : $market->browse($hub);
            return $data;
        }
        if (in_array($hub, ['property', 'vehicles', 'services', 'books'], true) && ($parts[1] ?? '') === 'category') {
            $category = $market->category($hub, end($parts));
            if (! $category) { return $this->missing($data); }
            $data['title'] = $this->short($category['name'].' | '.$hubs[$hub].' | Worldwide Adverts', 70);
            $data['description'] = $this->short('Browse '.$category['name'].' adverts in '.$hubs[$hub].' on Worldwide Adverts.', 155);
            $canonicalPath = '/'.$hub.'/category/'.rawurlencode($category['key']);
            $data['canonical'] = $origin.$canonicalPath;
            $data['schemas'] = [$this->breadcrumbs([[$hubs[$hub], '/'.$hub], [$category['name'], $canonicalPath]])];
            $data['content'] = $filtered ? '' : $market->browse($hub, $category);
            return $data;
        }
        $listing = null;
        if (($parts[1] ?? '') === 'category' && isset(config('public_seo.categories')[$hub]) && count($parts) >= 3) {
            $class = config('public_seo.categories')[$hub];
            $category = $this->category($class, end($parts));
            if (! $category) {
                if ($hub === 'buy-sell' || $hub === 'classifieds-ads') { return $this->missing($data); }
                $label = end($parts);
                if (! Str::isUuid($label)) {
                    $label = Str::headline($label);
                    $data['title'] = $this->short($label.' | '.$hubs[$hub].' | Worldwide Adverts', 70);
                    $data['description'] = $this->short('Browse '.$label.' adverts in '.$hubs[$hub].' on Worldwide Adverts.', 155);
                }
                return $data;
            }
            $name = $category->name ?? $category->title ?? $name;
            $data['title'] = $this->short($name.' | '.$hubs[$hub].' | Worldwide Adverts', 70);
            $data['description'] = $this->short('Browse '.$name.' adverts in '.$hubs[$hub].' on Worldwide Adverts.', 155);
            $data['schemas'] = [$this->breadcrumbs([[$hubs[$hub], '/'.$hub], [$name, $path]])];
            if ($hub === config('public_seo.pilot')) {
                $data['content'] = $this->categoryHtml($name, $category);
            }
        } elseif (isset(config('public_seo.listings')[$hub]) && count($parts) === 2 && ! in_array($parts[1], ['vacancies', 'seekers', 'templates', 'calculators', 'post', 'featured', 'trending', 'saved'], true)) {
            [$class, $parent] = config('public_seo.listings')[$hub];
            $listing = $this->listing($class, $parts[1]);
            if (! $listing || ! $this->genuine($listing)) {
                return $this->missing($data);
            }
            $data['title'] = $this->short($listing->title.' | Worldwide Adverts', 70);
            $data['description'] = $this->short($listing->description ?: $listing->title, 155);
            $data['canonical'] = $origin.$this->listingPath($hub, $listing);
            $data['image'] = $this->image($listing) ?: $data['image'];
            if (! $this->indexable($listing)) {
                $data['robots'] = 'noindex, follow';
            }
            $data['schemas'] = [$this->breadcrumbs([[$hubs[$parent], '/'.$parent], [$listing->title, $this->listingPath($hub, $listing)]])];
            if ($hub !== 'item') {
                $data['content'] = $market->detail($hub, $listing);
                $data['schemas'] = array_merge($data['schemas'], $market->schemas($hub, $listing, $data));
            }
            // Only genuine, visible product offers get offer markup.
            if ($hub === 'item') {
                $data['content'] = $this->listingHtml($listing);
                if ($listing->item_type === 'for_sale' && is_numeric($listing->price) && $this->image($listing)) {
                    $data['schemas'][] = [
                        '@context' => 'https://schema.org', '@type' => 'Product',
                        'name' => $listing->title, 'description' => $data['description'],
                        'image' => $data['image'], 'url' => $data['canonical'],
                        'offers' => ['@type' => 'Offer', 'url' => $data['canonical'],
                            'price' => (string) $listing->price, 'priceCurrency' => $listing->currency ?: 'USD',
                            'availability' => 'https://schema.org/InStock'],
                    ];
                }
            }
        } elseif ($hub === config('public_seo.pilot') && count($parts) === 1) {
            $data['content'] = $this->categoryHtml($hubs[$hub]);
        }
        if ($filtered) {
            // Filtered views remain in React; do not briefly show unfiltered listings.
            $data['content'] = '';
        } elseif ($data['content'] === '' && count($parts) === 1 && config('public_seo.hub_intros.'.$hub)) {
            // Sections with no list of their own still get a heading, a summary and links.
            $data['content'] = app(PublicMarketplaceService::class)->hubPage($hub);
        } elseif ($data['content'] === '' && count($parts) === 2 && in_array($hub, ['about', 'help'], true)) {
            $data['content'] = $this->infoContent($name, (string) config('public_seo.hub_intros.'.$hub));
        }

        return $data;
    }

    private function infoContent(string $title, string $summary): string
    {
        $market = app(PublicMarketplaceService::class);
        return '<main class="page-container py-6"><h1 class="text-2xl font-bold">'.e($title).'</h1><p>'.e($summary).'</p>'.$market->sectionLinks().$market->trustLinks().'</main>';
    }

    public function eligible(string $class): Builder
    {
        $model = new $class;
        $table = $model->getTable();
        $q = $class::query();
        if (method_exists($model, 'scopeActive')) {
            $q->active();
        } elseif (Schema::hasColumn($table, 'status')) {
            $q->where('status', 'active');
        }
        \App\Support\PublicAdvertVisibility::apply($q);
        if ($class === \App\Models\Book::class) { $q->whereNotNull('slug')->where('slug', '!=', ''); }
        if ($class === \App\Models\SponsoredAdvert::class) {
            // Only live businesses for sale; a listing drops out as soon as its paid period ends.
            $q->where('advert_type', 'business')->whereNotNull('slug')->where('slug', '!=', '')
                ->where(fn ($q) => $q->whereNull('sponsorship_end_date')->orWhere('sponsorship_end_date', '>', now()));
        }
        return $q;
    }

    private function listing(string $class, string $key): ?Model
    {
        $model = new $class;
        $q = $this->eligible($class);
        $id = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $key, $m) ? $m[0] : (preg_match('/^\d+(?:-|$)/', $key, $m) ? rtrim($m[0], '-') : $key);
        return $q->where(function ($q) use ($model, $id, $key) {
            $q->where($model->getKeyName(), $id);
            if (Schema::hasColumn($model->getTable(), 'slug')) {
                $q->orWhere('slug', $key);
            }
        })->first();
    }

    private function category(string $class, string $key): ?Model
    {
        $model = new $class;
        $q = $class::query();
        if (Schema::hasColumn($model->getTable(), 'is_active')) {
            $q->where('is_active', true);
        }
        return $q->where(function ($q) use ($model, $key) {
            $q->where($model->getKeyName(), $key);
            if (Schema::hasColumn($model->getTable(), 'slug')) {
                $q->orWhere('slug', $key);
            }
        })->first();
    }

    public function genuine(Model $row): bool
    {
        if ($row->getAttribute('is_demo') || $row->getAttribute('is_test')) {
            return false;
        }
        return ! preg_match('/\b(?:demo|sample|example|test|wwa)\b|world\s*wide\s*adverts/i', (string) $row->title)
            && ! preg_match('/\b(?:demo|seed|sample)\b/i', (string) $row->seller_email);
    }

    /**
     * Whether a page should be offered to search engines. Book adverts that only send the buyer to
     * another website are thin and near-identical, so they stay on the site but out of search results.
     */
    public function indexable(Model $row): bool
    {
        if ($row instanceof \App\Models\Book) {
            return in_array($row->soldByType(), config('public_seo.indexable_book_sold_by', ['wwa', 'seller']), true);
        }

        return true;
    }

    public function listingPath(string $prefix, Model $row): string
    {
        $key = $row->getAttribute('slug');
        if (! $key) {
            $key = in_array($prefix, ['item', 'property'], true) ? $row->getKey().'-'.Str::slug((string) $row->title) : (string) $row->getKey();
        }
        return '/'.$prefix.'/'.rawurlencode($key);
    }

    public function image(Model $row): ?string
    {
        if ($row instanceof \App\Models\Job) { return \App\Helpers\MediaUrlHelper::resolve($row->company_logo ?: $row->logo_url); }
        if ($row instanceof \App\Models\Vehicle) { return $row->main_image_url; }
        if ($row instanceof \App\Models\Book) { return $row->cover_image ? $row->cover_image_url : null; }
        if ($row instanceof \App\Models\Service) { return ($row->relationLoaded('media') ? $row->media->firstWhere('type', 'image') : $row->media()->images()->first())?->full_url; }
        $value = $row->cover_image ?? $row->main_image ?? $row->image ?? $row->images ?? $row->additional_images;
        if (is_string($value) && str_starts_with($value, '[')) {
            $value = json_decode($value, true);
        }
        if (is_array($value)) {
            $value = $value[0] ?? null;
            if (is_array($value)) {
                $value = $value['url'] ?? $value['path'] ?? null;
            }
        }
        if (! is_string($value) || $value === '' || preg_match('~example\.com|placeholder~i', $value)) {
            return null;
        }
        if (preg_match('~^https?://~i', $value)) {
            return $value;
        }
        return 'https://api.worldwideadverts.info/'.(str_starts_with(ltrim($value, '/'), 'storage/') ? ltrim($value, '/') : 'storage/'.ltrim($value, '/'));
    }

    private function categoryHtml(string $title, ?Model $category = null): string
    {
        $categories = BuySellCategory::where('is_active', true)->orderBy('sort_order')->get();
        $q = $this->eligible(BuySellAdvert::class)->latest();
        if ($category) {
            $ids = $categories->where('parent_id', $category->id)->pluck('id')->push($category->id);
            $q->where(fn ($q) => $q->whereIn('category_id', $ids)->orWhereIn('subcategory_id', $ids));
        }
        $rows = $q->limit(50)->get()->filter(fn ($r) => $this->genuine($r));
        $visibleCategories = $category ? $categories->where('parent_id', $category->id) : $categories->whereNull('parent_id');
        $market = app(PublicMarketplaceService::class);
        $html = '<main class="page-container py-6"><h1 class="text-2xl font-bold">'.e($title).'</h1>'.$market->intro('buy-sell', $category ? $title : null).'<nav aria-label="Categories"><a href="/buy-sell">Buy &amp; Sell</a><ul class="grid grid-cols-2 md:grid-cols-4 gap-3">';
        foreach ($visibleCategories as $c) {
            $html .= '<li><a href="/buy-sell/category/'.e($c->id).'">'.e($c->name).'</a></li>';
        }
        $html .= '</ul></nav><section aria-label="Current adverts">';
        foreach ($rows as $row) {
            $html .= '<article><h2><a href="'.e($this->listingPath('item', $row)).'">'.e($row->title).'</a></h2></article>';
        }
        return $html.'</section>'.$market->sectionLinks().$market->trustLinks().'</main>';
    }

    private function listingHtml(Model $row): string
    {
        $html = '<main class="page-container py-6"><nav><a href="/buy-sell">Buy &amp; Sell</a></nav><h1 class="text-2xl font-bold">'.e($row->title).'</h1>';
        if ($image = $this->image($row)) {
            $html .= '<img src="'.e($image).'" alt="'.e($row->title).'" width="640" loading="lazy">';
        }
        $html .= '<p>'.e(strip_tags((string) $row->description)).'</p>';
        $html .= '<p>'.e($row->currency).' '.e($row->price).'</p>';
        return $html.'</main>';
    }

    private function breadcrumbs(array $items): array
    {
        $crumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => config('public_seo.origin').'/']];
        foreach ($items as [$name, $path]) {
            $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $name, 'item' => config('public_seo.origin').$path];
        }
        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $crumbs];
    }

    private function missing(array $data): array
    {
        return array_replace($data, ['status' => 404, 'robots' => 'noindex, follow', 'title' => 'Advert not found | Worldwide Adverts', 'description' => 'This advert or category is no longer available.', 'schemas' => [], 'content' => '<main><h1>Page not found</h1><a href="/buy-sell">Browse Buy &amp; Sell</a></main>']);
    }

    private function short(string $text, int $length): string
    {
        return Str::limit(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $length, '');
    }
}
