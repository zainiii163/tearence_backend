<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\CategoryOverviewService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Every business category opens on an overview written in its own words. */
class CategoryOverviewTest extends TestCase
{
    use DatabaseTransactions;

    private const CATEGORIES = ['buy-sell', 'business', 'services', 'jobs', 'software', 'events', 'adverts', 'funding',
        'stores', 'books', 'vehicles', 'donations', 'images', 'classifieds', 'affiliate', 'resorts', 'investment'];

    private function headers(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Ada', 'last_name' => 'Owner',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
    }

    public function test_every_category_returns_tiles(): void
    {
        $c = $this->customer();
        foreach (self::CATEGORIES as $category) {
            $this->assertTrue(CategoryOverviewService::supports($category), $category);
            $res = $this->withHeaders($this->headers($c))->getJson('/api/v1/business/dashboard-stats?category='.$category);
            $res->assertOk();
            $tiles = $res->json('data.overview.tiles');
            $this->assertIsArray($tiles, "no tiles for {$category}");
            $this->assertGreaterThanOrEqual(3, count($tiles), $category);
        }
    }

    public function test_jobs_overview_counts_open_roles_and_applications(): void
    {
        $c = $this->customer();
        $catId = \DB::table('job_categories')->value('id');
        if (! $catId) {
            $this->markTestSkipped('No job category in the local database.');
        }
        foreach ([[1, 5], [0, 2]] as [$active, $apps]) {
            \App\Models\Job::forceCreate(array_filter([
                'user_id' => $c->customer_id, 'job_category_id' => $catId,
                'category_id' => \Schema::hasColumn('jobs', 'category_id') ? $catId : null,
                'title' => 'Role '.Str::random(4), 'slug' => 'role-'.Str::random(8), 'description' => 'd',
                'company_name' => 'Acme', 'country' => 'UK', 'city' => 'Leeds', 'work_type' => 'full_time',
                'experience_level' => 'entry', 'is_active' => $active, 'status' => 'active',
                'application_email' => 'a@acme.test', 'applications_count' => $apps, 'views_count' => 10,
            ], fn ($v) => $v !== null));
        }

        $res = $this->withHeaders($this->headers($c))->getJson('/api/v1/business/dashboard-stats?category=jobs');
        $res->assertOk();
        $tiles = collect($res->json('data.overview.tiles'))->pluck('value', 'label');
        $this->assertSame(1, $tiles['Open roles']);
        $this->assertSame(7, $tiles['Applications']);
        $this->assertSame(20, $tiles['Job views']);
        $this->assertSame(1, $tiles['Closed / paused']);
        $this->assertCount(2, $res->json('data.overview.rows'));
    }
}
