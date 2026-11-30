<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Services\BusinessDashboardStatsService;
use App\Services\UserAdvertInventoryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessDashboardStatsTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Stats', 'last_name' => 'Owner',
            'email' => Str::uuid().'@example.test', 'password_hash' => bcrypt('secret'),
        ]);
    }

    private function linkedUser(Customer $customer): User
    {
        $user = User::forceCreate([
            'user_id' => max((int) User::max('user_id'), (int) Customer::max('customer_id')) + 1000,
            'user_uid' => Str::random(13), 'first_name' => 'Stats', 'last_name' => 'Owner',
            'email' => $customer->email, 'password' => bcrypt('secret'),
        ]);
        $this->assertNotSame((int) $customer->customer_id, (int) $user->user_id);

        return $user;
    }

    private function ensureUserId(int $id): void
    {
        if (! User::where('user_id', $id)->exists()) {
            User::forceCreate([
                'user_id' => $id, 'user_uid' => Str::random(13), 'first_name' => 'Unrelated',
                'last_name' => 'User', 'email' => Str::uuid().'@example.test', 'password' => bcrypt('secret'),
            ]);
        }
    }

    private function book(int $owner, array $extra = []): void
    {
        DB::table('books')->insert(array_replace([
            'user_id' => $owner, 'title' => 'Owned book', 'slug' => (string) Str::uuid(),
            'description' => 'Test', 'price' => 10, 'book_type' => 'fiction',
            'author_name' => 'Author', 'country' => 'GB', 'language' => 'en', 'format' => 'ebook',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    public function test_books_use_linked_users_owner_and_inventory_lifecycle(): void
    {
        $customer = $this->customer();
        $linked = $this->linkedUser($customer);
        $other = $this->linkedUser($this->customer());
        $this->book($linked->user_id);
        $this->book($linked->user_id, ['status' => 'inactive']);
        $this->book($linked->user_id, ['status' => 'pending']);
        $this->book($linked->user_id, ['expires_at' => now()->subDay()]);
        $this->book($other->user_id, ['title' => 'Other owner']);
        $this->ensureUserId($customer->customer_id);
        $this->book($customer->customer_id, ['title' => 'Wrong ID namespace']);
        $payload = app(BusinessDashboardStatsService::class)->build('books', $customer->customer_id, $other->user_id);
        $this->assertSame(4, $payload['stats']['listings']);
        $this->assertSame(1, $payload['stats']['active_listings']);
        $this->assertCount(4, $payload['recent_listings']);
        $this->assertSame(4, array_sum(array_column($payload['trends'], 'listings')));
        $this->assertEqualsCanonicalizing(['active', 'paused', 'pending', 'expired'], array_column($payload['recent_listings'], 'status'));
        $this->assertSame(1, collect($payload['performance'])->firstWhere('key', 'listings')['value']);
        $this->assertSame(1, collect($payload['overview']['tiles'])->firstWhere('label', 'Books live')['value']);
    }

    public function test_customer_owned_categories_use_actual_tables_and_customer_namespace(): void
    {
        $customer = $this->customer();
        $linked = $this->linkedUser($customer);
        $other = $this->customer();
        $this->ensureUserId($customer->customer_id);
        $this->ensureUserId($other->customer_id);
        if (! Customer::find($linked->user_id)) {
            Customer::forceCreate(['customer_id' => $linked->user_id, 'customer_uid' => Str::random(10), 'first_name' => 'Unrelated', 'last_name' => 'Customer', 'email' => Str::uuid().'@example.test', 'password_hash' => bcrypt('secret')]);
        }
        $base = ['title' => 'Owned', 'description' => 'Test', 'country' => 'GB', 'city' => 'London', 'created_at' => now(), 'updated_at' => now()];
        $fixtures = [
            'buy-sell' => ['buy-sell', ['id' => (string) Str::uuid(), 'category_id' => DB::table('buysell_categories')->value('id'), 'condition' => 'new', 'price' => 10, 'seller_name' => 'Owner', 'seller_email' => 'owner@example.test']],
            'adverts' => ['sponsored', ['advert_type' => 'product', 'seller_name' => 'Owner', 'phone' => '123', 'email' => 'owner@example.test', 'sponsorship_price' => 10]],
            'images' => ['images', ['main_image' => 'test.jpg', 'contact_name' => 'Owner', 'contact_email' => 'owner@example.test', 'verification_status' => 'verified', 'is_active' => true]],
            'investment' => ['sponsored', ['advert_type' => 'business', 'seller_name' => 'Owner', 'phone' => '123', 'email' => 'owner@example.test', 'sponsorship_price' => 10]],
            'events' => ['events-venues', ['contact_name' => 'Owner', 'email' => 'owner@example.test']],
            'resorts' => ['resorts-travel', ['advert_type' => 'accommodation', 'contact_name' => 'Owner', 'phone_number' => '123', 'email' => 'owner@example.test']],
            'donations' => ['donations', ['category' => 'other', 'organizer_name' => 'Owner', 'organizer_email' => 'owner@example.test', 'goal_amount' => 100]],
            'funding' => ['funding', ['project_type' => 'personal', 'category' => 'other', 'problem_solved' => 'Test', 'vision_mission' => 'Test', 'why_matters_now' => 'Test', 'funding_goal' => 100, 'funding_deadline' => now()->addMonth()->toDateString()]],
            'vehicles' => ['vehicles', ['category_id' => DB::table('vehicle_categories')->value('id'), 'make_id' => DB::table('vehicle_makes')->value('id'), 'model_id' => DB::table('vehicle_models')->value('id'), 'year' => 2025]],
        ];
        foreach ($fixtures as $category => [$type, $fields]) {
            $source = UserAdvertInventoryService::sourceFor($type);
            $columns = Schema::getColumnListing($source['table']);
            $row = array_intersect_key(array_merge($base, $fields), array_flip($columns));
            foreach ([$customer->customer_id, $linked->user_id, $other->customer_id] as $i => $owner) {
                DB::table($source['table'])->insert(array_intersect_key(array_merge($row, isset($row['id']) ? ['id' => (string) Str::uuid()] : [], [
                    'slug' => (string) Str::uuid(), $source['owner_column'] => $owner, 'title' => $i === 0 ? 'Owned' : 'Other owner',
                ]), array_flip($columns)));
            }
            if (in_array('deleted_at', $columns, true)) {
                $deleted = array_merge($row, ['slug' => (string) Str::uuid(), $source['owner_column'] => $customer->customer_id, 'deleted_at' => now()]);
                if (isset($deleted['id'])) {
                    $deleted['id'] = (string) Str::uuid();
                }
                DB::table($source['table'])->insert(array_intersect_key($deleted, array_flip($columns)));
            }
            $payload = app(BusinessDashboardStatsService::class)->build($category, $customer->customer_id, $linked->user_id);
            $this->assertSame(1, $payload['stats']['listings'], $category);
            $this->assertCount(1, $payload['recent_listings'], $category);
            $this->assertSame('Owned', $payload['recent_listings'][0]['title'], $category);
            $this->assertSame(1, array_sum(array_column($payload['trends'], 'listings')), $category);
            $inventoryRows = app(UserAdvertInventoryService::class)->forCustomer($customer)->all()->where('type', $type);
            $this->assertSame($inventoryRows->where('state', 'active')->count(), $payload['stats']['active_listings'], $category);
        }
    }

    public function test_services_resolve_linked_owner_without_trusting_supplied_user_id(): void
    {
        $customer = $this->customer();
        $linked = $this->linkedUser($customer);
        $other = $this->linkedUser($this->customer());
        foreach ([$linked->user_id, $other->user_id] as $id) {
            DB::table('services')->insert([
                'user_id' => $id, 'category_id' => DB::table('service_categories')->value('id'),
                'title' => 'Service', 'slug' => (string) Str::uuid(), 'description' => 'Test',
                'starting_price' => 10, 'country' => 'GB', 'status' => 'active', 'created_at' => now(),
            ]);
        }
        $payload = app(BusinessDashboardStatsService::class)->build('services', $customer->customer_id, $other->user_id);
        $this->assertSame(1, $payload['stats']['listings']);
        $this->assertSame(1, $payload['stats']['active_listings']);
        $this->assertCount(1, $payload['recent_listings']);
        $this->assertSame(1, array_sum(array_column($payload['trends'], 'listings')));
    }

    public function test_customer_without_linked_user_cannot_see_supplied_users_books(): void
    {
        $customer = $this->customer();
        $other = $this->linkedUser($this->customer());
        $this->book($other->user_id);
        $payload = app(BusinessDashboardStatsService::class)->build('books', $customer->customer_id, $other->user_id);
        $this->assertSame(0, $payload['stats']['listings']);
        $this->assertSame([], $payload['recent_listings']);
        $this->assertFalse(User::where('email', $customer->email)->exists());
    }

    public function test_images_tiles_use_customer_id_and_read_only_inventory(): void
    {
        $customer = $this->customer();
        $linked = $this->linkedUser($customer);
        $this->ensureUserId($customer->customer_id);
        foreach ([[$customer->customer_id, 'verified', 1, 7], [$customer->customer_id, 'pending', 1, 3], [$customer->customer_id, 'verified', 0, 2], [$linked->user_id, 'verified', 1, 99]] as [$id, $verification, $active, $views]) {
            DB::table('images_adverts')->insert([
                'user_id' => $id, 'title' => 'Media', 'slug' => (string) Str::uuid(), 'description' => 'Test',
                'main_image' => 'test.jpg', 'contact_name' => 'Owner', 'contact_email' => 'owner@example.test',
                'verification_status' => $verification, 'is_active' => $active, 'views_count' => $views,
                'downloads_count' => 2, 'saves_count' => 1, 'created_at' => now(),
            ]);
        }
        $payload = app(BusinessDashboardStatsService::class)->build('images', $customer->customer_id, $linked->user_id);
        $this->assertSame(3, $payload['stats']['listings']);
        $this->assertSame(1, $payload['stats']['active_listings']);
        $tiles = collect($payload['overview']['tiles'])->pluck('value', 'label');
        $this->assertSame(3, $tiles['Media assets']);
        $this->assertSame(12, $tiles['Asset views']);
        $this->assertSame(6, $tiles['Downloads']);
        $this->assertSame('/dashboard?tab=commerce&sub=sales&mode=selling', $payload['overview']['manage_path']);
        $this->assertCount(3, $payload['overview']['rows']);
        $rows = app(UserAdvertInventoryService::class)->forCustomer($customer)->all()->where('type', 'images');
        foreach ($rows as $row) {
            $this->assertSame('/dashboard?tab=commerce&sub=sales&mode=selling', $row['manage_path']);
            $this->assertFalse($row['can_pause']);
            $this->assertFalse($row['can_renew']);
            $this->assertFalse($row['can_mark_sold']);
        }
    }

    public function test_investment_counts_only_owned_business_adverts_and_live_opportunities(): void
    {
        $customer = $this->customer();
        $other = $this->customer();
        foreach ([
            [$customer->customer_id, 'business', true, 'paid', now()->addMonth(), 5],
            [$customer->customer_id, 'business', false, 'paid', now()->addMonth(), 3],
            [$customer->customer_id, 'business', true, 'paid', now()->subDay(), 2],
            [$customer->customer_id, 'product', true, 'paid', now()->addMonth(), 90],
            [$other->customer_id, 'business', true, 'paid', now()->addMonth(), 99],
        ] as [$owner, $type, $active, $payment, $end, $views]) {
            DB::table('sponsored_adverts')->insert([
                'created_by' => $owner, 'title' => 'Sponsored', 'description' => 'Test', 'slug' => (string) Str::uuid(),
                'advert_type' => $type, 'country' => 'GB', 'city' => 'London', 'seller_name' => 'Owner',
                'phone' => '123', 'email' => 'owner@example.test', 'sponsorship_price' => 10,
                'is_active' => $active, 'payment_status' => $payment, 'sponsorship_end_date' => $end,
                'views_count' => $views, 'created_at' => now(),
            ]);
        }
        $payload = app(BusinessDashboardStatsService::class)->build('investment', $customer->customer_id, null);
        $this->assertSame(3, $payload['stats']['listings']);
        $this->assertSame(1, $payload['stats']['active_listings']);
        $this->assertCount(3, $payload['recent_listings']);
        $this->assertSame(3, array_sum(array_column($payload['trends'], 'listings')));
        $tiles = collect($payload['overview']['tiles'])->pluck('value', 'label');
        $this->assertSame(1, $tiles['Opportunities live']);
        $this->assertSame(10, $tiles['Deck views']);
        $this->assertCount(3, $payload['overview']['rows']);
    }

    public function test_store_products_are_scoped_through_customer_store_and_business_profile_is_preserved(): void
    {
        $customer = $this->customer();
        $other = $this->customer();
        foreach ([$customer, $other] as $owner) {
            $storeId = DB::table('customer_store')->insertGetId([
                'customer_id' => $owner->customer_id, 'slug' => (string) Str::uuid(),
                'store_name' => 'Store', 'company_name' => 'Company', 'company_no' => '1',
            ], 'store_id');
            foreach ([true, false] as $active) {
                DB::table('store_products')->insert([
                    'store_id' => $storeId, 'slug' => (string) Str::uuid(), 'title' => 'Product',
                    'price' => 10, 'is_active' => $active, 'created_at' => now(),
                ]);
            }
        }
        DB::table('customer_business')->insert([
            'customer_id' => $customer->customer_id, 'slug' => (string) Str::uuid(), 'business_name' => 'Company',
            'business_phone_number' => '123', 'business_address' => 'London', 'business_email' => 'owner@example.test',
            'category_profile' => json_encode(['leads' => 5, 'enquiries' => 3, 'views_30d' => 42]),
        ]);
        $this->ensureUserId($customer->customer_id);
        $this->ensureUserId($other->customer_id);
        foreach ([$customer->customer_id, $customer->customer_id, $other->customer_id] as $ownerId) {
            DB::table('business_affiliate_offers')->insert([
                'user_id' => $ownerId, 'affiliate_category_id' => DB::table('affiliate_categories')->value('id'),
                'business_name' => 'Company', 'product_service_title' => 'Offer', 'description' => 'Test',
                'country' => 'GB', 'commission_type' => 'percentage', 'commission_rate' => 10,
                'cookie_duration' => 30, 'tracking_link' => 'https://example.test', 'business_email' => 'owner@example.test',
            ]);
        }
        $service = app(BusinessDashboardStatsService::class);
        $store = $service->build('stores', $customer->customer_id, null);
        $this->assertSame(2, $store['stats']['listings']);
        $this->assertSame(2, $store['stats']['products']);
        $this->assertSame(1, $store['stats']['active_listings']);
        $this->assertCount(2, $store['recent_listings']);
        $this->assertSame(2, array_sum(array_column($store['trends'], 'listings')));
        $business = $service->build('business', $customer->customer_id, null);
        $this->assertSame(0, $business['stats']['listings']); // Original business profile never populated this counter.
        $this->assertSame(5, $business['stats']['leads']);
        $this->assertSame(3, $business['stats']['enquiries']);
        $this->assertSame(42, $business['stats']['views']);
        $affiliate = $service->build('affiliate', $customer->customer_id, null);
        $this->assertSame(2, $affiliate['stats']['offers']);
        $this->assertSame($affiliate['stats']['offers'], $affiliate['stats']['listings']);
        $this->assertSame($business['affiliate_summary'], $affiliate['affiliate_summary']);
    }

    public function test_software_management_targets_templates(): void
    {
        $customer = $this->customer();
        $payload = app(BusinessDashboardStatsService::class)->build('software', $customer->customer_id, null);
        $this->assertSame('/dashboard?tab=templates', $payload['overview']['manage_path']);
        $this->assertSame('business_templates', UserAdvertInventoryService::sourceFor('templates')['table']);
        $this->assertSame('templates', UserAdvertInventoryService::sourceFor('templates')['tab']);
    }

    public function test_missing_customer_never_falls_back_to_supplied_users_id(): void
    {
        $linked = $this->linkedUser($this->customer());
        $this->book($linked->user_id);
        $payload = app(BusinessDashboardStatsService::class)->build('books', null, $linked->user_id);
        $this->assertSame(0, $payload['stats']['listings']);
        $this->assertSame(0, $payload['stats']['active_listings']);
        $this->assertSame([], $payload['recent_listings']);
    }

    public function test_category_totals_are_not_capped_at_the_inventory_preview_limit(): void
    {
        $customer = $this->customer();
        $linked = $this->linkedUser($customer);
        $books = [];
        for ($i = 0; $i < 501; $i++) {
            $books[] = ['user_id' => $linked->user_id, 'title' => 'Owned title '.$i, 'slug' => (string) Str::uuid(),
                'description' => 'Test', 'price' => 10, 'book_type' => 'fiction', 'author_name' => 'Author',
                'country' => 'GB', 'language' => 'en', 'format' => 'ebook', 'status' => 'active',
                'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('books')->insert($books);
        $payload = app(BusinessDashboardStatsService::class)->build('books', $customer->customer_id, $linked->user_id);
        $this->assertSame(501, $payload['stats']['listings']);
        $this->assertSame(501, $payload['stats']['active_listings']);
        $this->assertSame(501, collect($payload['overview']['tiles'])->firstWhere('label', 'Books live')['value']);
    }
}
