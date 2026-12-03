<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Support\LinkedUserRow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fills a sample account with data in every dashboard so the team can see how each one looks.
 *
 * - Every row is titled "[Sample] ..." and kept private: listings are pending/draft/inactive, never public.
 * - Every row that is added is written to a manifest, so --cleanup removes exactly what was added.
 * - Nothing here touches real customers' data.
 *
 *   php artisan samples:dashboard-data --password=...      create the accounts and the data
 *   php artisan samples:dashboard-data --cleanup           remove all of it again
 */
class SeedSampleDashboardData extends Command
{
    protected $signature = 'samples:dashboard-data
        {--email=sample-dashboards@worldwideadverts.info : Login email of the sample account}
        {--password= : Password for the sample account (required when creating)}
        {--cleanup : Remove everything this command added}
        {--dry-run : Show what would be added without writing anything}';

    protected $description = 'Create a sample account with private sample data in every dashboard';

    /** Tables whose rows are not listings: they keep today's date. */
    private const CURRENT_DATED = [
        'service_orders', 'store_orders', 'travel_bookings', 'venue_bookings', 'funding_pledges', 'donation_contributions',
        'community_posts', 'customer_notifications',
    ];

    private array $manifest = [];
    private array $schemaCache = [];
    private int $errors = 0;
    private bool $dry = false;
    private int $ownerId = 0;
    private int $guestId = 0;

    public function handle(): int
    {
        $this->dry = (bool) $this->option('dry-run');
        $email = strtolower(trim((string) $this->option('email')));
        $path = storage_path('app/samples/dashboard-'.Str::slug($email).'.json');

        if ($this->option('cleanup')) {
            return $this->cleanup($path);
        }
        if (File::exists($path)) {
            $this->error("Sample data for {$email} already exists. Run with --cleanup first to remove it.");

            return self::FAILURE;
        }
        $password = (string) $this->option('password');
        if (! $this->dry && strlen($password) < 12) {
            $this->error('Give --password with at least 12 characters.');

            return self::FAILURE;
        }

        DB::beginTransaction();
        try {
            $this->createAccounts($email, $password);
            $this->seedListings();
            $this->seedOrdersAndBookings();
            $this->seedMoneyAndSocial();
            if ($this->dry) {
                DB::rollBack();
            } else {
                DB::commit();
                File::ensureDirectoryExists(dirname($path));
                File::put($path, json_encode($this->manifest, JSON_PRETTY_PRINT));
            }
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Stopped, nothing was saved: '.$e->getMessage());

            return self::FAILURE;
        }

        $counts = collect($this->manifest)->where('type', 'row')->countBy('table')->sortKeys();
        foreach ($counts as $table => $n) {
            $this->line(sprintf('  %-28s %d', $table, $n));
        }
        $this->info(($this->dry ? 'Dry run: ' : '').count($this->manifest).' items, '.$this->errors.' skipped rows. Login: '.$email);

        return self::SUCCESS;
    }

    // ---------------------------------------------------------------- accounts

    private function createAccounts(string $email, string $password): void
    {
        $owner = $this->makeCustomer($email, 'Sample', 'Business Owner', $password ?: Str::random(20), true);
        $this->ownerId = (int) $owner->customer_id;

        $guest = $this->makeCustomer(Str::replaceFirst('@', '-guest@', $email), 'Sample', 'Guest', Str::random(24), false);
        $this->guestId = (int) $guest->customer_id;

        // The sample business is a general Business, so its business dashboard shows the Business tabs
        $payload = [
            'customer_id' => $this->ownerId,
            'business_name' => '[Sample] Sample Business Ltd',
            'business_description' => 'Sample business with sample data in every dashboard.',
            'business_phone_number' => '+44 20 7946 0000',
            'business_address' => '1 Sample Street, London, UK',
            'city' => 'London',
            'country' => 'United Kingdom',
            'business_email' => $email,
            'business_website' => 'https://worldwideadverts.info',
            'business_owner' => 'Sample Business Owner',
            'status' => 'active',
            'personal_email' => $email,
            'personal_phone_number' => '+44 20 7946 0000',
        ];
        if (Schema::hasColumn('customer_business', 'business_category_slug')) {
            $payload['business_category_slug'] = 'business';
        }
        if (! $this->dry) {
            $business = CustomerBusiness::updateOrCreate(['slug' => 'sample-dashboards-business'], $payload);
            $this->manifest[] = ['type' => 'row', 'table' => 'customer_business', 'pk' => 'id', 'id' => $business->getKey()];
        }
    }

    private function makeCustomer(string $email, string $first, string $last, string $password, bool $business): Customer
    {
        if ($this->dry) {
            return new Customer(['customer_id' => $business ? 900000001 : 900000002]);
        }
        if (Customer::where('email', $email)->exists()) {
            throw new \RuntimeException("{$email} already exists as a real account. Pick another --email.");
        }
        $attrs = [
            'customer_uid' => 's'.Str::lower(Str::random(7)),
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'password_hash' => Hash::make($password),
            'email_verified_at' => now(),
        ];
        foreach (['phone' => '+44 20 7946 0000', 'city' => 'London', 'country' => 'United Kingdom'] as $col => $val) {
            if (Schema::hasColumn('customer', $col)) {
                $attrs[$col] = $val;
            }
        }
        if ($business) {
            if (Schema::hasColumn('customer', 'user_type')) {
                $attrs['user_type'] = 'business';
            }
            if (Schema::hasColumn('customer', 'business_category')) {
                $attrs['business_category'] = 'business';
            }
        }
        // Marked as verified so posting limits and the verification reminder do not get in the way of looking around
        if (Schema::hasColumn('customer', 'kyc_status')) {
            $attrs['kyc_status'] = 'verified';
        }
        if (Schema::hasColumn('customer', 'kyc_verified_at')) {
            $attrs['kyc_verified_at'] = now();
        }
        $customer = Customer::create($attrs);
        $this->manifest[] = ['type' => 'row', 'table' => 'customer', 'pk' => 'customer_id', 'id' => $customer->customer_id];

        $hadUser = DB::table('users')->where('user_id', $customer->customer_id)->exists();
        LinkedUserRow::ensure((int) $customer->customer_id);
        if (! $hadUser) {
            $this->manifest[] = ['type' => 'row', 'table' => 'users', 'pk' => 'user_id', 'id' => $customer->customer_id];
        }

        return $customer;
    }

    // ---------------------------------------------------------------- listings

    private function seedListings(): void
    {
        $o = $this->ownerId;

        foreach ([
            ['[Sample] Used iPhone 14, 128GB', 'Electronics', 420],
            ['[Sample] Car batteries, pack of 10', 'Motors', 650],
            ['[Sample] Phone cases, bulk', 'Electronics', 45],
        ] as [$title, $cat, $price]) {
            $this->row('buysell_adverts', [
                'id' => (string) Str::uuid(), 'title' => $title, 'price' => $price, 'category_id' => $this->firstId('buysell_categories'),
                'condition' => 'good', 'seller_name' => 'Sample Business Ltd', 'seller_email' => 'sample@worldwideadverts.info',
            ]);
        }

        foreach (['[Sample] Sofa for sale, collect only', '[Sample] Room to rent, central London'] as $t) {
            $this->row('classified_ads', ['title' => $t, 'body' => 'Sample classified notice for the dashboard.', 'contact_name' => 'Sample Owner']);
        }

        foreach ([['[Sample] Mobile mechanic, we come to you', 80], ['[Sample] Logo and brand design', 150], ['[Sample] House cleaning', 60]] as [$t, $p]) {
            $this->row('services', ['title' => $t, 'starting_price' => $p, 'status' => 'draft']);
        }

        foreach ([['[Sample] 2 bed flat to rent', 'rent', 'residential'], ['[Sample] Bed & Breakfast guest house for sale', 'buy', 'bed_and_breakfast'], ['[Sample] Industrial unit to lease', 'lease', 'industrial'], ['[Sample] Retail shop to let', 'rent', 'commercial']] as [$t, $cat, $type]) {
            $this->row('properties', ['title' => $t, 'category' => $cat, 'property_type' => $type, 'price' => 250000, 'cover_image' => '']);
        }

        $cars = $this->firstId('vehicle_categories', 'id', ['slug' => 'cars']) ?? $this->firstId('vehicle_categories');
        foreach ([['[Sample] 2019 Ford Focus saloon for sale', 'sale', 9500], ['[Sample] 2020 BMW 3 Series saloon for sale', 'sale', 18900], ['[Sample] Mercedes minibus hire, 16 seats', 'hire', 180], ['[Sample] Toyota Corolla car hire, per day', 'hire', 45], ['[Sample] Cab and chauffeur, airport runs', 'transport_service', 60]] as [$t, $type, $price]) {
            $this->row('vehicles', ['title' => $t, 'advert_type' => $type, 'price' => $price, 'category_id' => $cars,
                'make_id' => $this->firstId('vehicle_makes'), 'model_id' => $this->firstId('vehicle_models'), 'year' => 2020, 'status' => 'pending']);
        }

        foreach (['[Sample] Sales assistant, London', '[Sample] Delivery driver, Manchester'] as $t) {
            $this->row('jobs', ['title' => $t, 'category_id' => $this->firstId('job_categories'), 'company_name' => 'Sample Business Ltd', 'application_email' => 'jobs@worldwideadverts.info', 'is_active' => 0]);
        }

        foreach (['[Sample] Starting a small business: a guide', '[Sample] Cooking for one: easy recipes'] as $t) {
            $this->row('books', ['title' => $t, 'price' => 6.99, 'book_type' => 'ebook', 'format' => 'ebook', 'country' => 'GB', 'language' => 'en', 'author_name' => 'Sample Author', 'status' => 'pending']);
        }

        $this->row('events_venues_adverts', ['title' => '[Sample] Summer networking evening', 'advert_type' => 'event', 'event_date' => now()->addDays(40)->toDateString(), 'status' => 'draft', 'is_active' => 0, 'contact_name' => 'Sample Owner', 'email' => 'events@worldwideadverts.info']);
        $this->venueId = $this->row('events_venues_adverts', ['title' => '[Sample] The Garden Hall, wedding venue', 'advert_type' => 'venue', 'capacity' => 150, 'status' => 'draft', 'is_active' => 0, 'contact_name' => 'Sample Owner', 'email' => 'venue@worldwideadverts.info']);

        foreach ([
            ['[Sample] Airport pickup and drop-off (taxi)', 'transport', ['transport_type' => 'airport_pickup', 'price_per_trip' => 55]],
            ['[Sample] City taxi and private driver', 'transport', ['transport_type' => 'taxi_chauffeur', 'price_per_trip' => 25]],
            ['[Sample] Car hire, economy', 'transport', ['transport_type' => 'car_hire', 'price_per_trip' => 40]],
            ['[Sample] Guided city tour', 'experience', ['experience_type' => 'guided_tours', 'price_per_service' => 35]],
            ['[Sample] Bed & Breakfast, double room', 'accommodation', ['accommodation_type' => 'bnb', 'price_per_night' => 85]],
        ] as [$t, $type, $extra]) {
            $id = $this->row('resorts_travel_adverts', array_merge(['title' => $t, 'advert_type' => $type, 'is_active' => 0, 'phone_number' => '+44 20 7946 0000', 'contact_name' => 'Sample Owner', 'email' => 'travel@worldwideadverts.info'], $extra));
            if ($id && str_contains($t, 'Airport')) {
                $this->taxiId = $id;
            }
        }

        foreach ([['[Sample] Community kitchen build', 15000, 4200], ['[Sample] Eco packaging start-up', 40000, 12600]] as [$t, $goal, $raised]) {
            $id = $this->row('funding_projects', ['title' => $t, 'funding_goal' => $goal, 'funding_deadline' => now()->addDays(45)->toDateString(), 'status' => 'draft', 'is_active' => 0]);
            $this->fundingProjects[] = [$id, $raised];
        }

        foreach ([['[Sample] School books for 100 children', 8000, 2150], ['[Sample] Clean water well', 12000, 5400]] as [$t, $goal, $raised]) {
            $id = $this->row('donations', ['title' => $t, 'goal_amount' => $goal, 'current_amount' => $raised, 'organizer_name' => 'Sample Trust', 'organizer_email' => 'donations@worldwideadverts.info', 'category' => 'education', 'status' => 'draft', 'is_active' => 0]);
            $this->donationIds[] = [$id, $raised];
        }

        foreach (['[Sample] 10% stake in a coffee roastery', '[Sample] Franchise opportunity, fitness studio'] as $t) {
            $this->row('sponsored_adverts', ['title' => $t, 'advert_type' => 'business', 'sponsorship_price' => 25, 'payment_status' => 'paid', 'is_active' => 0, 'seller_name' => 'Sample Business Ltd', 'phone' => '+44 20 7946 0000', 'email' => 'invest@worldwideadverts.info']);
        }
        foreach (['[Sample] Premium sponsored advert'] as $t) {
            $this->row('sponsored_adverts', ['title' => $t, 'advert_type' => 'product', 'sponsorship_price' => 30, 'payment_status' => 'paid', 'is_active' => 0, 'seller_name' => 'Sample Business Ltd', 'phone' => '+44 20 7946 0000', 'email' => 'sponsored@worldwideadverts.info']);
        }
        $this->row('featured_adverts', ['title' => '[Sample] Featured advert', 'advert_type' => 'product', 'upsell_price' => 20, 'payment_status' => 'paid', 'is_active' => 0, 'contact_name' => 'Sample Owner', 'contact_email' => 'featured@worldwideadverts.info', 'starts_at' => now(), 'expires_at' => now()->addDays(14)]);
        $this->row('promoted_adverts', ['title' => '[Sample] Promoted advert', 'advert_type' => 'product', 'status' => 'draft', 'is_active' => 0, 'main_image' => '', 'seller_name' => 'Sample Business Ltd', 'phone' => '+44 20 7946 0000', 'email' => 'promoted@worldwideadverts.info']);

        foreach (['[Sample] Banner: summer offer', '[Sample] Banner: new range'] as $t) {
            $this->row('banner_ads', ['title' => $t, 'business_name' => 'Sample Business Ltd', 'email' => 'banner@worldwideadverts.info', 'banner_size' => '728x90', 'banner_image' => '', 'destination_link' => 'https://worldwideadverts.info', 'banner_category_id' => $this->firstId('banner_categories'), 'status' => 'pending', 'is_active' => 0]);
        }

        foreach (['[Sample] Mountain at sunrise', '[Sample] City skyline at night'] as $t) {
            $this->row('images_adverts', ['title' => $t, 'main_image' => '', 'contact_name' => 'Sample Owner', 'contact_email' => 'images@worldwideadverts.info', 'is_active' => 0]);
        }

        $this->storeId = $this->row('customer_store', ['store_name' => '[Sample] Sample Store', 'company_name' => 'Sample Business Ltd', 'company_no' => '00000000', 'status' => 'inactive']);
        foreach ([['[Sample] Wireless earbuds', 39], ['[Sample] Phone charger, 2-pack', 12]] as [$t, $p]) {
            $this->storeProductIds[] = $this->row('store_products', ['title' => $t, 'price' => $p, 'store_id' => $this->storeId, 'is_active' => 0, 'stock' => 25]);
        }
    }

    private $venueId = null;
    private $taxiId = null;
    private array $fundingProjects = [];
    private array $donationIds = [];
    private $storeId = null;
    private array $storeProductIds = [];

    // ---------------------------------------------------------------- orders and bookings

    private function seedOrdersAndBookings(): void
    {
        $o = $this->ownerId;
        $g = $this->guestId;

        // The guest provides one service and one taxi, so the sample account also has things it booked and bought
        $guestService = $this->row('services', ['title' => '[Sample] Guest plumbing service', 'starting_price' => 70, 'status' => 'draft'], $g);
        $guestTaxi = $this->row('resorts_travel_adverts', ['title' => '[Sample] Guest taxi company, city rides', 'advert_type' => 'transport', 'transport_type' => 'taxi_chauffeur', 'price_per_trip' => 28, 'is_active' => 0, 'phone_number' => '+44 20 7946 0001', 'contact_name' => 'Sample Guest', 'email' => 'guest@worldwideadverts.info'], $g);
        $ownService = DB::table('services')->where('user_id', $o)->where('title', 'like', '%mechanic%')->value('id');

        // Service orders: the guest bought the sample mechanic; the sample account bought plumbing
        if ($ownService) {
            $this->row('service_orders', ['service_id' => $ownService, 'buyer_id' => $g, 'seller_id' => $o, 'total_price' => 80, 'seller_amount' => 76, 'platform_fee' => 4, 'status' => 'in_progress', 'payment_status' => 'paid', 'paid_at' => now()->subDays(2), 'buyer_notes' => 'Sample order: please check the brakes.'], null);
        }
        if ($guestService) {
            $this->row('service_orders', ['service_id' => $guestService, 'buyer_id' => $o, 'seller_id' => $g, 'total_price' => 70, 'seller_amount' => 66.5, 'platform_fee' => 3.5, 'status' => 'completed', 'payment_status' => 'paid', 'paid_at' => now()->subDays(9), 'completed_at' => now()->subDays(6)], null);
        }

        // Taxi bookings: one the sample account booked, one received on its airport pickup listing
        if ($guestTaxi) {
            $this->row('travel_bookings', $this->booking($guestTaxi, $o, 'Sample Business Owner', 5, 28, 'confirmed'), null);
            $this->row('travel_bookings', $this->booking($guestTaxi, $o, 'Sample Business Owner', -12, 28, 'completed'), null);
        }
        if ($this->taxiId) {
            $this->row('travel_bookings', $this->booking($this->taxiId, $g, 'Sample Guest', 3, 55, 'pending'), null);
            $this->row('travel_bookings', $this->booking($this->taxiId, $g, 'Sample Guest', -20, 55, 'completed'), null);
        }

        // A venue booking request for the sample venue
        if ($this->venueId && Schema::hasTable('venue_bookings')) {
            $this->row('venue_bookings', ['venue_id' => $this->venueId, 'user_id' => $g, 'contact_name' => 'Sample Guest', 'contact_email' => 'guest@worldwideadverts.info', 'contact_phone' => '+44 20 7946 0001', 'event_type' => 'Wedding', 'event_date' => now()->addDays(60)->toDateString(), 'guests' => 90, 'status' => 'pending', 'message' => 'Sample request for the dashboard.'], null);
        }

        // Store orders received
        if ($this->storeId) {
            foreach ([[$this->storeProductIds[0] ?? null, '[Sample] Wireless earbuds x2', 78], [$this->storeProductIds[1] ?? null, '[Sample] Phone charger, 2-pack x10', 120]] as [$pid, $t, $amt]) {
                $this->row('store_orders', ['store_product_id' => $pid, 'store_id' => $this->storeId, 'buyer_id' => $g, 'seller_id' => $o, 'title' => $t, 'amount' => $amt, 'seller_amount' => round($amt * 0.97, 2), 'platform_fee' => round($amt * 0.03, 2), 'payment_status' => 'paid'], null);
            }
        }
    }

    private function booking($advertId, int $userId, string $guestName, int $dayOffset, float $price, string $status): array
    {
        $date = now()->addDays($dayOffset)->toDateString();

        return ['advert_id' => $advertId, 'user_id' => $userId, 'start_date' => $date, 'end_date' => $date, 'guests' => 2, 'guest_name' => $guestName,
            'guest_email' => 'guest@worldwideadverts.info', 'guest_phone' => '+44 20 7946 0001', 'option_label' => 'Taxi ride', 'price_unit' => 'trip', 'quantity' => 1,
            'price_per_unit' => $price, 'total_price' => $price, 'currency' => 'GBP', 'status' => $status];
    }

    // ---------------------------------------------------------------- money, social, notifications

    private function seedMoneyAndSocial(): void
    {
        $g = $this->guestId;
        $o = $this->ownerId;

        foreach ($this->fundingProjects as [$id, $raised]) {
            if ($id && Schema::hasTable('funding_pledges')) {
                $this->row('funding_pledges', ['customer_id' => $g, 'funding_project_id' => $id, 'amount' => $raised, 'currency' => 'GBP', 'status' => 'completed'], null);
            }
        }
        foreach ($this->donationIds as [$id, $raised]) {
            if ($id && Schema::hasTable('donation_contributions')) {
                $this->row('donation_contributions', ['donation_id' => $id, 'customer_id' => $g, 'donor_name' => 'Sample Guest', 'amount' => $raised, 'currency' => 'GBP', 'payment_status' => 'completed'], null);
            }
        }

        foreach ([['Sample post: our new shop opens Saturday', 12, 3], ['Sample post: thank you for 100 customers', 31, 9]] as [$t, $likes, $shares]) {
            if (Schema::hasTable('community_posts')) {
                $this->row('community_posts', ['post_id' => (string) Str::uuid(), 'user_id' => $o, 'title' => '[Sample] '.$t, 'content' => 'Sample post for the Social pages dashboard.', 'reactions_count' => $likes, 'shares_count' => $shares], null, false);
            }
        }

        foreach ([['Booking confirmed', 'Sample: your taxi booking is confirmed.'], ['New order', 'Sample: you received an order for 2 earbuds.'], ['Funding update', 'Sample: your project reached 28% of its goal.']] as [$title, $msg]) {
            $this->row('customer_notifications', ['customer_id' => $o, 'type' => 'sale', 'title' => '[Sample] '.$title, 'message' => $msg], null, false);
        }
    }

    // ---------------------------------------------------------------- engine

    /**
     * Adds one row, filling every required column, keeping it private, and writing it to the manifest.
     * $owner: the owner id (default the sample business), or null to leave ownership columns exactly as given.
     * Returns the new row's key, or null when the row had to be skipped.
     */
    private function row(string $table, array $values, ?int $owner = -1, bool $private = true)
    {
        if (! Schema::hasTable($table)) {
            $this->warn("  skipped {$table}: table does not exist");
            $this->errors++;

            return null;
        }
        $meta = $this->meta($table);
        $owner = $owner === -1 ? $this->ownerId : $owner;
        $row = [];

        foreach ($meta['columns'] as $name => $c) {
            if (array_key_exists($name, $values)) {
                $row[$name] = $values[$name];
                continue;
            }
            if ($c['auto']) {
                continue;
            }
            if ($owner && in_array($name, ['user_id', 'customer_id', 'seller_id', 'owner_id'], true)) {
                $row[$name] = $owner;
                continue;
            }
            $title = $values['title'] ?? $values['store_name'] ?? 'sample';
            if ($name === 'slug') {
                $row[$name] = Str::slug($title).'-'.Str::lower(Str::random(6));
                continue;
            }
            if (in_array($name, ['created_at', 'updated_at'], true)) {
                $row[$name] = now();
                continue;
            }
            if ($c['required'] && isset($meta['fks'][$name])) {
                [$refTable, $refCol] = $meta['fks'][$name];
                $ref = DB::table($refTable)->orderBy($refCol)->value($refCol);
                if ($ref !== null) {
                    $row[$name] = $ref;
                    continue;
                }
            }
            if (! $c['required']) {
                if ($v = $this->nicety($name, $c)) {
                    $row[$name] = $v[0];
                }
                continue;
            }
            $row[$name] = $this->fill($name, $c);
        }

        if ($private) {
            $row = $this->makePrivate($meta, $row, array_keys($values));
        }

        // Listings are dated two years back so they never show up in "recent activity" feeds,
        // which list the newest rows whatever their status. Orders, bookings and payments keep today's date.
        if ($private && ! in_array($table, self::CURRENT_DATED, true)) {
            foreach (['created_at', 'updated_at'] as $stamp) {
                if (isset($meta['columns'][$stamp]) && ! array_key_exists($stamp, $values)) {
                    $row[$stamp] = now()->subYears(2);
                }
            }
        }

        // Unique string columns (other than slug) get a random tail so re-runs never collide
        foreach ($meta['unique'] as $col) {
            if (! array_key_exists($col, $values) && isset($row[$col]) && is_string($row[$col]) && $col !== 'slug' && ! in_array($col, ['email', 'customer_uid'], true)) {
                $row[$col] = Str::limit($row[$col], 40, '').'-'.Str::lower(Str::random(5));
            }
        }

        if ($this->dry) {
            $this->manifest[] = ['type' => 'row', 'table' => $table, 'pk' => $meta['pk'], 'id' => 'dry'];

            return 'dry';
        }

        try {
            DB::beginTransaction(); // savepoint: one bad row must not abort the others
            if ($meta['pkAuto']) {
                $id = DB::table($table)->insertGetId($row);
            } else {
                DB::table($table)->insert($row);
                $id = $row[$meta['pk']] ?? null;
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->warn("  skipped {$table}: ".Str::limit(preg_replace('/\s+/', ' ', $e->getMessage()), 160));
            $this->errors++;

            return null;
        }
        $this->manifest[] = ['type' => 'row', 'table' => $table, 'pk' => $meta['pk'], 'id' => $id];

        return $id;
    }

    private function meta(string $table): array
    {
        if (isset($this->schemaCache[$table])) {
            return $this->schemaCache[$table];
        }
        $cols = [];
        foreach (DB::select('select column_name n, data_type d, column_type ct, is_nullable nl, column_default df, extra ex, column_key k from information_schema.columns where table_schema = database() and table_name = ?', [$table]) as $c) {
            $cols[$c->n] = [
                'type' => $c->d, 'ctype' => $c->ct, 'auto' => str_contains($c->ex, 'auto_increment') || str_contains($c->ex, 'GENERATED'),
                'required' => $c->nl === 'NO' && $c->df === null && ! str_contains($c->ex, 'auto_increment') && ! str_contains($c->ex, 'GENERATED'),
                'key' => $c->k,
            ];
        }
        $fks = [];
        foreach (DB::select('select column_name c, referenced_table_name r, referenced_column_name rc from information_schema.key_column_usage where table_schema = database() and table_name = ? and referenced_table_name is not null', [$table]) as $f) {
            $fks[$f->c] = [$f->r, $f->rc];
        }
        $unique = [];
        foreach (DB::select('select column_name c from information_schema.statistics where table_schema = database() and table_name = ? and non_unique = 0 and index_name <> "PRIMARY"', [$table]) as $u) {
            $unique[] = $u->c;
        }
        $pk = collect($cols)->filter(fn ($c) => $c['key'] === 'PRI')->keys()->first() ?? 'id';

        return $this->schemaCache[$table] = ['columns' => $cols, 'fks' => $fks, 'unique' => $unique, 'pk' => $pk, 'pkAuto' => (bool) ($cols[$pk]['auto'] ?? false)];
    }

    /** A value for a required column that has no default. */
    private function fill(string $name, array $c)
    {
        $type = $c['type'];
        if ($type === 'enum') {
            preg_match_all("/'([^']*)'/", $c['ctype'], $m);
            $options = $m[1];
            foreach ($options as $o) {
                if (! in_array($o, ['cancelled', 'rejected', 'expired', 'deleted', 'failed', 'refunded'], true)) {
                    return $o;
                }
            }

            return $options[0] ?? '';
        }
        if (in_array($type, ['int', 'bigint', 'smallint', 'mediumint', 'tinyint'], true)) {
            return str_ends_with($name, '_id') ? 1 : 0;
        }
        if (in_array($type, ['decimal', 'float', 'double'], true)) {
            return 100;
        }
        if ($type === 'year') {
            return 2022;
        }
        if ($type === 'date') {
            return str_contains($name, 'deadline') || str_contains($name, 'end') ? now()->addDays(45)->toDateString() : now()->toDateString();
        }
        if (in_array($type, ['datetime', 'timestamp'], true)) {
            return str_contains($name, 'expire') || str_contains($name, 'end') ? now()->addDays(30) : now();
        }
        if ($type === 'time') {
            return '12:00:00';
        }
        if ($type === 'json') {
            return '[]';
        }
        if (in_array($type, ['text', 'mediumtext', 'longtext'], true)) {
            return 'Sample text for this dashboard. This is not a real listing.';
        }
        // varchar / char
        if ($c['ctype'] === 'char(36)') {
            return (string) Str::uuid();
        }
        $n = Str::lower($name);

        return match (true) {
            str_contains($n, 'email') => 'sample@worldwideadverts.info',
            str_contains($n, 'phone') => '+44 20 7946 0000',
            str_contains($n, 'currency') => 'GBP',
            str_contains($n, 'country') => 'United Kingdom',
            str_contains($n, 'city') => 'London',
            str_contains($n, 'image'), str_contains($n, 'logo'), str_contains($n, 'photo') => '',
            str_contains($n, 'url'), str_contains($n, 'link'), str_contains($n, 'website') => 'https://worldwideadverts.info',
            str_contains($n, 'title'), str_contains($n, 'name') => 'Sample',
            default => 'Sample',
        };
    }

    /** Nice-to-have values for optional columns, so dashboards do not look empty. */
    private function nicety(string $name, array $c): ?array
    {
        return match ($name) {
            'description', 'overview' => ['Sample description for this dashboard. This is not a real listing.'],
            'tagline' => ['Sample tagline'],
            'currency', 'ticket_currency', 'salary_currency' => ['GBP'],
            'country' => ['United Kingdom'],
            'city' => ['London'],
            'views', 'views_count' => [random_int(20, 400)],
            'enquiries_count', 'saves_count', 'likes_count', 'shares_count' => [random_int(1, 25)],
            'contact_name' => ['Sample Owner'],
            'contact_email', 'email', 'seller_email' => ['sample@worldwideadverts.info'],
            'contact_phone', 'phone', 'phone_number', 'seller_phone' => ['+44 20 7946 0000'],
            'payment_status' => in_array($c['type'], ['enum'], true) ? null : ['paid'],
            default => null,
        };
    }

    /** Keeps a sample row off the public site: pending / draft / inactive, never live. */
    private function makePrivate(array $meta, array $row, array $given): array
    {
        $cols = $meta['columns'];
        foreach (['approved', 'is_approved'] as $flag) {
            if (isset($cols[$flag]) && ! in_array($flag, $given, true)) {
                $row[$flag] = 0;
            }
        }
        if (isset($cols['status']) && ! in_array('status', $given, true)) {
            $row['status'] = $this->privateStatus($cols['status']);
        }
        if (isset($cols['is_active']) && ! in_array('is_active', $given, true) && ! isset($cols['approved'])) {
            $row['is_active'] = 0;
        }
        if (isset($cols['active']) && ! isset($cols['approved']) && ! in_array('active', $given, true)) {
            $row['active'] = 0;
        }

        return $row;
    }

    private function privateStatus(array $col): string
    {
        if ($col['type'] === 'enum') {
            preg_match_all("/'([^']*)'/", $col['ctype'], $m);
            foreach (['pending', 'draft', 'inactive', 'paused'] as $want) {
                if (in_array($want, $m[1], true)) {
                    return $want;
                }
            }

            return $m[1][0];
        }

        return 'pending';
    }

    private function firstId(string $table, string $col = 'id', array $where = [])
    {
        if (! Schema::hasTable($table)) {
            return null;
        }
        $q = DB::table($table);
        foreach ($where as $k => $v) {
            $q->where($k, $v);
        }

        return $q->orderBy($col)->value($col);
    }

    // ---------------------------------------------------------------- cleanup

    private function cleanup(string $path): int
    {
        if (! File::exists($path)) {
            $this->info('Nothing to remove: no manifest at '.$path);

            return self::SUCCESS;
        }
        $items = array_reverse(json_decode(File::get($path), true) ?: []);
        $removed = 0;
        DB::beginTransaction();
        try {
            // Everything this command added, newest first
            foreach ($items as $item) {
                if (($item['type'] ?? '') === 'row' && Schema::hasTable($item['table']) && ! in_array($item['table'], ['customer', 'users'], true)) {
                    $removed += DB::table($item['table'])->where($item['pk'], $item['id'])->delete();
                }
            }

            // Then whatever the two sample accounts created by being used: logins, notifications, posts, orders...
            $ids = collect($items)->where('table', 'customer')->pluck('id')->map(fn ($i) => (int) $i)->all();
            if ($ids) {
                foreach (DB::select('select table_name t, column_name c from information_schema.columns where table_schema = database() and column_name in ("customer_id","user_id","buyer_id","seller_id") and table_name not in ("customer","users","migrations")') as $col) {
                    $isView = DB::selectOne('select table_type tt from information_schema.tables where table_schema = database() and table_name = ?', [$col->t]);
                    if (($isView->tt ?? '') !== 'BASE TABLE') {
                        continue;
                    }
                    try {
                        $removed += DB::table($col->t)->whereIn($col->c, $ids)->delete();
                    } catch (Throwable $e) {
                        // A row another record still points at: leave it, the account row is removed below
                    }
                }
            }

            // Sign-in records are keyed by email
            $emails = $ids ? DB::table('customer')->whereIn('customer_id', $ids)->pluck('email')->all() : [];
            if ($ids && Schema::hasTable('login_logs')) {
                $removed += DB::table('login_logs')->whereIn('email', $emails)->delete();
            }

            // Finally the accounts themselves, and the linked users rows
            foreach ($items as $item) {
                if (($item['type'] ?? '') === 'row' && in_array($item['table'], ['customer', 'users'], true)) {
                    $removed += DB::table($item['table'])->where($item['pk'], $item['id'])->delete();
                }
            }
            if ($ids) {
                $removed += DB::table('users')->whereIn('user_id', $ids)->delete();
                if (! empty($emails)) {
                    $removed += DB::table('users')->whereIn('email', $emails)->delete();
                }
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Cleanup stopped, nothing was removed: '.$e->getMessage());

            return self::FAILURE;
        }
        File::delete($path);
        $this->info("Removed {$removed} rows.");

        return self::SUCCESS;
    }
}
