<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stock, sales and running costs for the vehicles / property demo business accounts,
 * so their dashboard finances have something to show.
 *
 * Listings are created paused (not on the public site); they still count as stock on the dashboard.
 * Dates are relative to today, so re-running moves the history forward. Safe to run more than once.
 *
 * php artisan db:seed --class=DashboardFinanceDemoSeeder --force
 */
class DashboardFinanceDemoSeeder extends Seeder
{
    private const VEHICLES_EMAIL = 'vehicles-demo@worldwideadverts.info';

    private const PROPERTY_EMAIL = 'property-demo@worldwideadverts.info';

    public function run(): void
    {
        $vehiclesOwner = DB::table('customer')->where('email', self::VEHICLES_EMAIL)->value('customer_id');
        $propertyOwner = DB::table('customer')->where('email', self::PROPERTY_EMAIL)->value('customer_id');

        if ($vehiclesOwner) {
            $this->seedVehicles((int) $vehiclesOwner);
            $this->seedEntries((int) $vehiclesOwner, 'vehicles', $this->vehicleEntries());
        } else {
            $this->command?->warn('No '.self::VEHICLES_EMAIL.' account; run BusinessCategoryDashboardUserSeeder first.');
        }

        if ($propertyOwner) {
            $this->seedProperties((int) $propertyOwner);
            $this->seedEntries((int) $propertyOwner, 'property', $this->propertyEntries());
        } else {
            $this->command?->warn('No '.self::PROPERTY_EMAIL.' account; run BusinessCategoryDashboardUserSeeder first.');
        }
    }

    private function seedVehicles(int $owner): void
    {
        // [make, model, title, year, type, price, sale_status, bought days ago, purchase price, sold days ago, sold price, fleet status]
        $stock = [
            ['Ford', 'Focus', '2021 Ford Focus ST-Line 1.0 EcoBoost', 2021, 'sale', 14995, 'available', 60, 11200, null, null, null],
            ['BMW', '3 Series', '2019 BMW 320d M Sport Saloon', 2019, 'sale', 18750, 'under_offer', 35, 15400, null, null, null],
            ['Toyota', 'Corolla', '2022 Toyota Corolla 1.8 Hybrid Design', 2022, 'sale', 19495, 'available', 20, 16800, null, null, null],
            ['Volkswagen', 'Golf', '2020 Volkswagen Golf Life 1.5 TSI', 2020, 'sale', 13250, 'available', null, null, null, null, 'maintenance'],
            ['Audi', 'A3', '2020 Audi A3 Sportback 35 TFSI S line', 2020, 'sale', 17495, 'sold', 215, 13900, 180, 16950, null],
            ['Nissan', 'Qashqai', '2019 Nissan Qashqai 1.3 DIG-T N-Connecta', 2019, 'sale', 12995, 'sold', 150, 9800, 120, 12400, null],
            ['Kia', 'Sportage', '2021 Kia Sportage 1.6 GDi 2', 2021, 'sale', 21995, 'sold', 95, 17950, 62, 21300, null],
            ['Honda', 'Jazz', '2017 Honda Jazz 1.3 i-VTEC SE', 2017, 'sale', 7695, 'sold', 55, 5600, 21, 7450, null],
            ['Ford', 'Transit', '2021 Ford Transit Custom 280 L1 (hire)', 2021, 'hire', 85, 'available', null, null, null, null, 'in_service'],
            ['Mercedes-Benz', 'Sprinter', '2020 Mercedes-Benz Sprinter 314 CDI (hire)', 2020, 'hire', 110, 'available', null, null, null, null, 'available'],
        ];

        $saleCategory = $this->vehicleCategory(['cars-for-sale', 'cars']);
        $hireCategory = $this->vehicleCategory(['vans', 'cars-for-hire', 'cars']);

        foreach ($stock as [$makeName, $modelName, $title, $year, $type, $price, $status, $boughtAgo, $cost, $soldAgo, $soldPrice, $fleet]) {
            [$makeId, $modelId] = $this->makeAndModel($makeName, $modelName);

            DB::table('vehicles')->updateOrInsert(
                ['user_id' => $owner, 'title' => $title],
                [
                    'category_id' => $type === 'hire' ? $hireCategory : $saleCategory,
                    'make_id' => $makeId,
                    'model_id' => $modelId,
                    'custom_model' => $modelName,
                    'description' => 'Demo stock for the vehicles business dashboard.',
                    'advert_type' => $type,
                    'condition' => 'good',
                    'year' => $year,
                    'price' => $price,
                    'currency' => 'GBP',
                    'price_type' => $type === 'hire' ? 'per_day' : 'fixed',
                    'country' => 'United Kingdom',
                    'city' => 'Coventry',
                    'status' => 'approved',
                    'is_active' => false,
                    'fleet_status' => $fleet ?? ($status === 'sold' ? 'sold' : 'available'),
                    'enquiries' => $status === 'sold' ? 0 : random_int(3, 14),
                    'sale_status' => $status,
                    'sold_price' => $soldPrice,
                    'sold_at' => $soldAgo ? now()->subDays($soldAgo)->toDateString() : null,
                    'acquired_for_resale' => $cost !== null,
                    'purchase_price' => $cost,
                    'purchased_at' => $boughtAgo ? now()->subDays($boughtAgo)->toDateString() : null,
                    'created_at' => now()->subDays($boughtAgo ?? 30),
                    'updated_at' => now(),
                ]
            );
        }
    }

    private function seedProperties(int $owner): void
    {
        // [title, category, type, price, sale_status, bought days ago, purchase price, sold/let days ago, sold price, bedrooms]
        $stock = [
            ['3 bed semi-detached house, Headingley', 'buy', 'residential', 285000, 'available', 120, 228000, null, null, 3],
            ['2 bed city centre apartment, Leeds Dock', 'buy', 'residential', 189950, 'under_offer', null, null, null, null, 2],
            ['Light industrial unit, Kirkstall Road', 'buy', 'commercial', 425000, 'available', 180, 352000, null, null, null],
            ['4 bed detached house, Harrogate', 'auction', 'residential', 510000, 'available', null, null, null, null, 4],
            ['1 bed apartment to let, Chapel Allerton', 'rent', 'residential', 950, 'available', null, null, null, null, 1],
            ['Office suite to lease, Wellington Place', 'lease', 'commercial', 2400, 'available', null, null, null, null, null],
            ['2 bed terrace, Meanwood (refurbished)', 'buy', 'residential', 219000, 'sold', 245, 168000, 150, 214000, 2],
            ['3 bed semi-detached house, Roundhay', 'buy', 'residential', 315000, 'sold', 210, 255000, 95, 312500, 3],
            ['Studio flat to let, Hyde Park', 'rent', 'residential', 825, 'let', null, null, 60, 825, 0],
            ['4 bed family home, Horsforth', 'buy', 'residential', 399950, 'sold', null, null, 30, 398000, 4],
        ];

        $cover = DB::table('properties')->whereNotNull('cover_image')->where('cover_image', '!=', '')->value('cover_image') ?? 'properties/placeholder.jpg';

        foreach ($stock as [$title, $category, $type, $price, $status, $boughtAgo, $cost, $soldAgo, $soldPrice, $beds]) {
            $slug = 'demo-finance-'.Str::slug($title);

            DB::table('properties')->updateOrInsert(
                ['slug' => $slug],
                [
                    'user_id' => $owner,
                    'title' => $title,
                    'category' => $category,
                    'property_type' => $type,
                    'country' => 'United Kingdom',
                    'city' => 'Leeds',
                    'price' => $price,
                    'currency' => 'GBP',
                    'cover_image' => $cover,
                    'description' => 'Demo stock for the property business dashboard.',
                    'seller_name' => 'Homes & Estates Partners',
                    'seller_phone' => '+44 113 000 0000',
                    'seller_email' => self::PROPERTY_EMAIL,
                    'bedrooms' => $beds,
                    'enquiries' => in_array($status, ['sold', 'let'], true) ? 0 : random_int(2, 11),
                    'active' => false,
                    'sale_status' => $status,
                    'sold_price' => $soldPrice,
                    'sold_at' => $soldAgo ? now()->subDays($soldAgo)->toDateString() : null,
                    'acquired_for_resale' => $cost !== null,
                    'purchase_price' => $cost,
                    'purchased_at' => $boughtAgo ? now()->subDays($boughtAgo)->toDateString() : null,
                    'created_at' => now()->subDays($boughtAgo ?? 45),
                    'updated_at' => now(),
                ]
            );
        }
    }

    /** [entry_type, group, label, amount, days ago] */
    private function vehicleEntries(): array
    {
        return [
            ['expense', 'Repairs & servicing', 'Service and brake pads: Kia Sportage', 640, 80],
            ['expense', 'Repairs & servicing', 'Timing belt and service: Audi A3', 890, 200],
            ['expense', 'MOT & road tax', 'MOTs for sale stock', 270, 45],
            ['expense', 'Valeting & preparation', 'Full valet and paint correction (4 cars)', 520, 50],
            ['expense', 'Auction fees', 'BCA buyer fees: BMW 320d and Corolla', 735, 30],
            ['expense', 'Vehicle insurance', 'Motor trade insurance (quarter)', 1450, 15],
            ['expense', 'Rent & utilities', 'Forecourt rent', 2200, 10],
            ['ad_spend', 'Advertising elsewhere', 'AutoTrader listings', 380, 25],
            ['income', 'Hire & lease income', 'Van hire: Ford Transit Custom', 1870, 40],
            ['income', 'Hire & lease income', 'Van hire: Mercedes Sprinter', 2310, 12],
            ['income', 'Other income', 'Warranty and GAP insurance commission', 460, 35],
        ];
    }

    private function propertyEntries(): array
    {
        return [
            ['expense', 'Repairs & refurbishment', 'Kitchen and bathroom refit: Meanwood terrace', 14800, 200],
            ['expense', 'Repairs & refurbishment', 'Redecoration and flooring: Roundhay semi', 8650, 160],
            ['expense', 'Legal & conveyancing', 'Conveyancing on Headingley purchase', 1650, 118],
            ['expense', 'Stamp duty & taxes', 'Stamp duty: Kirkstall Road unit', 11100, 178],
            ['expense', 'Agent fees', 'Auction listing fee: Harrogate house', 1200, 40],
            ['expense', 'Mortgage interest', 'Bridging loan interest', 3420, 20],
            ['expense', 'Insurance', 'Landlord and vacant property insurance', 980, 70],
            ['ad_spend', 'Advertising elsewhere', 'Rightmove and Zoopla listings', 650, 28],
            ['income', 'Rental income', 'Rent: Hyde Park studio', 825, 30],
            ['income', 'Rental income', 'Rent: Hyde Park studio', 825, 1],
            ['income', 'Other income', 'Sales commission: Horsforth family home', 5970, 28],
        ];
    }

    /** Replaces this seeder's own entries on the demo account; anything else on the account is left alone. */
    private function seedEntries(int $owner, string $category, array $entries): void
    {
        DB::table('business_finance_entries')
            ->where('customer_id', $owner)
            ->where('category_key', $category)
            ->whereIn('label', array_column($entries, 2))
            ->delete();

        DB::table('business_finance_entries')->insert(array_map(fn ($e) => [
            'customer_id' => $owner,
            'category_key' => $category,
            'entry_type' => $e[0],
            'group' => $e[1],
            'label' => $e[2],
            'amount' => $e[3],
            'currency' => 'GBP',
            'occurred_on' => now()->subDays($e[4])->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $entries));
    }

    private function vehicleCategory(array $slugs): int
    {
        foreach ($slugs as $slug) {
            $id = DB::table('vehicle_categories')->where('slug', $slug)->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return (int) DB::table('vehicle_categories')->value('id');
    }

    /** @return array{0: int, 1: int} make id and model id; falls back to the make's first model, then any model. */
    private function makeAndModel(string $make, string $model): array
    {
        $makeId = DB::table('vehicle_makes')->where('name', $make)->value('id');
        $query = DB::table('vehicle_models');
        $row = $makeId
            ? ((clone $query)->where('make_id', $makeId)->where('name', $model)->first(['id', 'make_id'])
                ?? (clone $query)->where('make_id', $makeId)->first(['id', 'make_id']))
            : null;
        $row ??= $query->first(['id', 'make_id']);

        return [(int) $row->make_id, (int) $row->id];
    }
}
