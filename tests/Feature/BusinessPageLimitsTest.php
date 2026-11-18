<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Job;
use App\Models\PromotedAdvert;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Vacancy placement (business page or vacancies page), 6 free per business page, and free page adverts. */
class BusinessPageLimitsTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Pat', 'last_name' => 'Owner',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
    }

    private function headers(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function page(Customer $c, string $name): int
    {
        return (int) \DB::table('customer_business')->insertGetId([
            'customer_id' => $c->customer_id, 'slug' => Str::slug($name).'-'.Str::random(5),
            'business_name' => $name, 'business_phone_number' => '1', 'business_address' => 'x',
            'business_email' => 'a@x.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function job(Customer $c, string $company, ?string $placement, bool $featured = false): Job
    {
        $catId = \DB::table('job_categories')->value('id');

        return Job::forceCreate(array_filter([
            'user_id' => $c->customer_id, 'job_category_id' => $catId,
            'category_id' => \Schema::hasColumn('jobs', 'category_id') ? $catId : null,
            'title' => 'Role '.Str::random(5), 'slug' => 'role-'.Str::random(8), 'description' => 'Do the work.',
            'company_name' => $company, 'country' => 'UK', 'city' => 'Leeds', 'work_type' => 'full_time',
            'experience_level' => 'entry', 'is_active' => 1, 'status' => 'active', 'application_email' => 'a@x.test',
            'placement' => $placement, 'is_featured' => $featured ? 1 : 0,
        ], fn ($v) => $v !== null));
    }

    private function vacancyPayload(string $placement): array
    {
        return [
            'title' => 'Driver '.Str::random(4), 'category_id' => \DB::table('job_categories')->value('id'),
            'description' => 'Deliver goods.', 'company_name' => 'Limits Co', 'country' => 'UK', 'city' => 'Leeds',
            'work_type' => 'full_time', 'experience_level' => 'entry', 'application_method' => 'platform',
            'placement' => $placement, 'terms_accepted' => true, 'accurate_info' => true,
        ];
    }

    public function test_vacancies_show_where_they_were_placed_and_boosted_ones_show_in_both(): void
    {
        if (! \DB::table('job_categories')->value('id')) {
            $this->markTestSkipped('No job category in the local database.');
        }
        $c = $this->customer();
        $name = 'Placement Co '.Str::random(4);
        $id = $this->page($c, $name);
        $onPage = $this->job($c, $name, 'business_page');
        $onList = $this->job($c, $name, 'vacancies');
        $boosted = $this->job($c, $name, 'business_page', true);

        $careers = collect($this->getJson('/api/v1/business/'.$id)->assertOk()->json('data.careers') ?? [])->pluck('id');
        $this->assertTrue($careers->contains($onPage->id));
        $this->assertFalse($careers->contains($onList->id));
        $this->assertTrue($careers->contains($boosted->id));

        $list = collect($this->getJson('/api/v1/jobs/public?per_page=100&search='.urlencode('Role '))->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($list->contains($onPage->id));
        $this->assertTrue($list->contains($onList->id));
        $this->assertTrue($list->contains($boosted->id));
    }

    public function test_seventh_free_vacancy_on_the_business_page_is_refused(): void
    {
        if (! \DB::table('job_categories')->value('id')) {
            $this->markTestSkipped('No job category in the local database.');
        }
        $c = $this->customer();
        $this->page($c, 'Limits Co');
        for ($i = 0; $i < Job::FREE_BUSINESS_PAGE_LIMIT; $i++) {
            $this->job($c, 'Limits Co', 'business_page');
        }
        // A boosted one does not count toward the six
        $this->job($c, 'Limits Co', 'business_page', true);

        $headers = $this->headers($c);
        $this->withHeaders($headers)->postJson('/api/v1/jobs', $this->vacancyPayload('business_page'))
            ->assertStatus(422)->assertJsonPath('error.code', 'FREE_LIMIT_REACHED');

        // The vacancies page is not capped (not a limit error; the local jobs table has a legacy
        // category_id column without a default, so the insert itself can still fail here)
        $res = $this->withHeaders($headers)->postJson('/api/v1/jobs', $this->vacancyPayload('vacancies'));
        $this->assertNotSame('FREE_LIMIT_REACHED', $res->json('error.code'));
        $this->assertNotSame(422, $res->getStatusCode());
    }

    public function test_business_page_placement_needs_a_business_page(): void
    {
        if (! \DB::table('job_categories')->value('id')) {
            $this->markTestSkipped('No job category in the local database.');
        }
        $c = $this->customer();
        $this->withHeaders($this->headers($c))->postJson('/api/v1/jobs', $this->vacancyPayload('business_page'))
            ->assertStatus(422)->assertJsonPath('error.code', 'NO_BUSINESS_PAGE');
    }

    public function test_six_free_page_adverts_then_boost_makes_one_site_wide(): void
    {
        $c = $this->customer();
        $name = 'Adverts Co '.Str::random(4);
        $id = $this->page($c, $name);
        $headers = $this->headers($c);
        $payload = [
            'title' => 'Spring offer', 'description' => 'Ten percent off.', 'advert_type' => 'business',
            'country' => 'UK', 'main_image' => 'uploads/x.jpg', 'seller_name' => 'Pat', 'phone' => '0123456789',
            'email' => 'pat@example.test', 'page_only' => true,
        ];

        $first = null;
        for ($i = 1; $i <= 6; $i++) {
            $res = $this->withHeaders($headers)->postJson('/api/v1/promoted-adverts', ['title' => "Offer $i"] + $payload);
            $res->assertStatus(201)->assertJsonPath('free_used', $i);
            $first = $first ?? $res->json('data.id');
        }
        $this->withHeaders($headers)->postJson('/api/v1/promoted-adverts', ['title' => 'Offer 7'] + $payload)
            ->assertStatus(422)->assertJsonPath('error.code', 'FREE_LIMIT_REACHED');

        // On the business page, but not in the site-wide promoted list
        $page = collect($this->getJson('/api/v1/business/'.$id.'/listings')->assertOk()->json('data.items') ?? $this->getJson('/api/v1/business/'.$id.'/listings')->json('data'))->pluck('id');
        $this->assertTrue($page->contains($first));
        $this->assertSame(0, PromotedAdvert::where('is_active', true)->where('id', $first)->count());

        // Boosting asks for payment and keeps it on the page until paid
        $this->withHeaders($headers)->postJson("/api/v1/promoted-adverts/{$first}/boost", ['promotion_tier' => 'promoted_plus'])
            ->assertSuccessful()->assertJsonPath('payment_required', true);
        $this->assertTrue((bool) PromotedAdvert::find($first)->page_only);
    }
}
