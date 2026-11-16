<?php

namespace Tests\Feature;

use App\Models\Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Online Services (Clive, Oct 2026): Fiverr-style category groups and searches that
 * return the closest services, best match first.
 */
class ServiceSearchTest extends TestCase
{
    use DatabaseTransactions;

    private function service(string $title, string $categorySlug, string $description = 'Fast delivery.'): Service
    {
        return Service::forceCreate([
            'user_id' => 1,
            'category_id' => DB::table('service_categories')->where('slug', $categorySlug)->value('id'),
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::random(6),
            'description' => $description,
            'starting_price' => 50,
            'country' => 'United Kingdom',
            'status' => 'active',
        ]);
    }

    private function titles(string $search): array
    {
        return collect($this->getJson('/api/v1/services?per_page=50&search='.urlencode($search))->assertOk()->json('data.data'))
            ->pluck('title')->all();
    }

    public function test_categories_are_grouped_like_fiverr(): void
    {
        $mains = collect($this->getJson('/api/v1/services/categories')->assertOk()->json('mains'));

        $this->assertSame(
            ['Graphics & Design', 'Programming & Tech', 'Digital Marketing', 'Writing & Translation', 'Video & Animation', 'AI Services', 'Business', 'Social Media & Growth'],
            $mains->pluck('name')->all()
        );
        $tech = collect($mains->firstWhere('slug', 'programming-tech')['children'])->pluck('slug')->all();
        $this->assertSame(['web-development', 'wordpress', 'app-software', 'it-consultancy'], $tech);
        $marketing = collect($mains->firstWhere('slug', 'digital-marketing')['children'])->pluck('slug')->all();
        $this->assertContains('google-ads', $marketing);
    }

    public function test_a_group_lists_services_from_all_its_sub_categories(): void
    {
        $this->service('ZZ Shop website build', 'web-development');
        $this->service('ZZ WordPress speed fix', 'wordpress');
        $this->service('ZZ Flyer design', 'print-design');

        $titles = collect($this->getJson('/api/v1/services?per_page=50&category_slug=programming-tech')->json('data.data'))
            ->pluck('title')->filter(fn ($t) => str_starts_with($t, 'ZZ'))->values()->all();

        $this->assertEqualsCanonicalizing(['ZZ Shop website build', 'ZZ WordPress speed fix'], $titles);
    }

    public function test_search_matches_any_word_and_plurals(): void
    {
        $this->service('ZZ Modern logo for your startup', 'logo-design');
        $this->service('ZZ Brochure layout', 'print-design');

        $this->assertContains('ZZ Modern logo for your startup', $this->titles('logos'));
        $this->assertContains('ZZ Modern logo for your startup', $this->titles('I need a logo or brand mark'));
        $this->assertNotContains('ZZ Brochure layout', $this->titles('logos'));
    }

    public function test_search_finds_services_by_category_name(): void
    {
        $this->service('ZZ Quick fixes for your site', 'wordpress');

        $this->assertContains('ZZ Quick fixes for your site', $this->titles('wordpress'));
        $this->assertContains('ZZ Quick fixes for your site', $this->titles('programming'));
    }

    public function test_closest_match_comes_first(): void
    {
        $this->service('ZZ Social media posts', 'content-marketing', 'Includes seo friendly captions.');
        $this->service('ZZ SEO audit and keyword plan', 'seo');

        $titles = array_values(array_filter($this->titles('seo audit'), fn ($t) => str_starts_with($t, 'ZZ')));

        $this->assertSame('ZZ SEO audit and keyword plan', $titles[0]);
        $this->assertContains('ZZ Social media posts', $titles);
    }
}
