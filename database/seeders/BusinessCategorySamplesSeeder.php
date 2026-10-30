<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Sample listings so no business directory category opens as an empty page (Clive, Oct 2026).
 * Three per category, owned by one sample account with a random password nobody knows.
 * Safe to re-run: upserts by slug. Real businesses replace these over time; delete them from Filament.
 */
class BusinessCategorySamplesSeeder extends Seeder
{
    /** local id (business_category_slug) => [api category slug, [[name, what they do, city, country]...]] */
    private const SAMPLES = [
        'retail' => ['retail-shopping', [
            ['Harbour Street Boutique', 'Independent fashion and gifts with a click-and-collect service.', 'London', 'United Kingdom'],
            ['Greenfield Home Store', 'Everyday homeware, kitchen and storage for modern homes.', 'Manchester', 'United Kingdom'],
            ['Citywide Electronics Mart', 'Phones, accessories and small appliances with warranty.', 'Lagos', 'Nigeria'],
        ]],
        'restaurants' => ['restaurants-food', [
            ['Saffron Table', 'Family-run kitchen serving fresh, seasonal dishes for dine-in and takeaway.', 'London', 'United Kingdom'],
            ['Bayside Grill House', 'Charcoal grills, seafood and a weekend brunch menu.', 'Accra', 'Ghana'],
            ['Little Lagos Kitchen', 'Home-style West African dishes and party catering.', 'Birmingham', 'United Kingdom'],
        ]],
        'services' => ['professional-services', [
            ['Meridian Accounting Partners', 'Bookkeeping, tax returns and payroll for small businesses.', 'Leeds', 'United Kingdom'],
            ['Brightline Legal Support', 'Contracts, company formation and employment advice.', 'Toronto', 'Canada'],
            ['Northstar Consulting', 'Business planning and growth strategy for start-ups.', 'Nairobi', 'Kenya'],
        ]],
        'healthcare' => ['healthcare-wellness', [
            ['Oakview Family Clinic', 'General practice, vaccinations and health checks.', 'Bristol', 'United Kingdom'],
            ['Pure Motion Physiotherapy', 'Sports injury, back pain and rehabilitation.', 'Sydney', 'Australia'],
            ['Calm Mind Counselling', 'One-to-one counselling in person and online.', 'Dublin', 'Ireland'],
        ]],
        'education' => ['education-training', [
            ['BrightPath Tutors', 'Maths, English and science tutoring for ages 7 to 18.', 'Liverpool', 'United Kingdom'],
            ['SkillForge Academy', 'Short courses in digital marketing and web design.', 'Abuja', 'Nigeria'],
            ['Lingua Bridge Language School', 'Spoken English and business language classes.', 'Johannesburg', 'South Africa'],
        ]],
        'automotive' => ['automotive', [
            ['Carservices 365', 'Servicing, MOT preparation and repairs with fixed prices.', 'London', 'United Kingdom'],
            ['Apex Tyres and Wheels', 'Tyre fitting, balancing and alloy refurbishment.', 'Sheffield', 'United Kingdom'],
            ['Roadside Rescue Garage', 'Breakdown recovery and mobile mechanics.', 'Houston', 'United States'],
        ]],
        'real-estate' => ['real-estate', [
            ['Keystone Property Agents', 'Lettings and sales across the city centre.', 'Glasgow', 'United Kingdom'],
            ['Horizon Homes Realty', 'Residential sales, valuations and property management.', 'Los Angeles', 'United States'],
            ['Palm Court Estates', 'Apartments and serviced offices to rent.', 'Dubai', 'United Arab Emirates'],
        ]],
        'entertainment' => ['entertainment-leisure', [
            ['Starlight Events and DJs', 'DJs, sound and lighting for weddings and parties.', 'Manchester', 'United Kingdom'],
            ['Funzone Family Park', 'Indoor play, arcade and birthday party rooms.', 'Melbourne', 'Australia'],
            ['Open Mic Comedy Club', 'Weekly stand-up nights and private bookings.', 'Chicago', 'United States'],
        ]],
        'travel' => ['travel-hospitality', [
            ['Wanderlust Travel Desk', 'Tailor-made holidays and group trips.', 'London', 'United Kingdom'],
            ['Riverside Boutique Hotel', 'Twenty rooms, breakfast included, near the old town.', 'Edinburgh', 'United Kingdom'],
            ['Safari Link Tours', 'Guided safaris and airport transfers.', 'Nairobi', 'Kenya'],
        ]],
        'beauty' => ['beauty-personal-care', [
            ['Glow Studio Salon', 'Hair, nails and skincare by appointment.', 'Birmingham', 'United Kingdom'],
            ['The Gentlemen Barbers', 'Cuts, beard trims and hot towel shaves.', 'Lagos', 'Nigeria'],
            ['Serene Spa and Beauty', 'Facials, massage and bridal packages.', 'Mumbai', 'India'],
        ]],
        'pets' => ['pet-services', [
            ['Happy Paws Grooming', 'Dog grooming and nail trims, walk-ins welcome.', 'Leeds', 'United Kingdom'],
            ['Pet Hotel Retreat', 'Boarding and daycare for dogs and cats.', 'Vancouver', 'Canada'],
            ['Whiskers Veterinary Care', 'Check-ups, vaccinations and emergency advice.', 'Cape Town', 'South Africa'],
        ]],
        'home-garden' => ['home-garden', [
            ['Evergreen Landscaping', 'Garden design, lawn care and patios.', 'Bristol', 'United Kingdom'],
            ['FixIt Home Repairs', 'Plumbing, electrics and general repairs.', 'Manchester', 'United Kingdom'],
            ['Cozy Interiors Studio', 'Interior design and furnishing for homes and offices.', 'Toronto', 'Canada'],
        ]],
        'technology' => ['technology-electronics', [
            ['ByteWorks IT Support', 'Managed IT, laptop repairs and network set-up.', 'London', 'United Kingdom'],
            ['Pixel Forge Web Studio', 'Websites, online shops and branding.', 'Berlin', 'Germany'],
            ['Circuit Doctor Repairs', 'Phone, tablet and console repairs while you wait.', 'Jakarta', 'Indonesia'],
        ]],
        'sports-fitness' => ['sports-fitness', [
            ['Ironhouse Gym', 'Open 24 hours with classes and personal training.', 'Liverpool', 'United Kingdom'],
            ['Stride Running Club', 'Group runs and coaching for all levels.', 'Sydney', 'Australia'],
            ['Zen Flow Yoga', 'Yoga and pilates studio with online classes.', 'Delhi', 'India'],
        ]],
        'industrial' => ['industrial-manufacturing', [
            ['Precision Parts Engineering', 'CNC machining and short-run production.', 'Sheffield', 'United Kingdom'],
            ['Steelbridge Fabrication', 'Structural steel, welding and installation.', 'Houston', 'United States'],
            ['PackRight Industrial Supplies', 'Pallets, packaging and warehouse equipment.', 'Karachi', 'Pakistan'],
        ]],
        'non-profit' => ['non-profit-religious', [
            ['Hope Community Trust', 'Food bank and youth mentoring programmes.', 'Birmingham', 'United Kingdom'],
            ['Grace Fellowship Church', 'Sunday services, community groups and outreach.', 'Accra', 'Ghana'],
            ['Clean Water Alliance', 'Funds boreholes and sanitation for rural villages.', 'Nairobi', 'Kenya'],
        ]],
    ];

    public function run(): void
    {
        $owner = Customer::firstOrCreate(
            ['email' => 'sample.directory@worldwideadverts.info'],
            [
                'first_name' => 'Sample',
                'last_name' => 'Directory',
                'password_hash' => Hash::make(Str::random(48)),
                'email_verified_at' => now(),
                'user_type' => 'business',
                'customer_uid' => Str::random(10),
            ]
        );

        // The directory lists 16 categories but BusinessCategorySeeder only created 15
        Category::firstOrCreate(['slug' => 'non-profit-religious'], [
            'name' => 'Non-Profit & Religious',
            'description' => 'Charities, churches, mosques, temples and community groups',
            'icon' => 'heart',
            'parent_id' => null,
            'is_active' => true,
            'sort_order' => 16,
        ]);

        $added = 0;
        foreach (self::SAMPLES as $local => [$apiSlug, $rows]) {
            $categoryId = Category::where('slug', $apiSlug)->value('category_id');
            if (! $categoryId) {
                $this->command?->warn("Category {$apiSlug} not found, skipped.");

                continue;
            }

            foreach ($rows as [$name, $about, $city, $country]) {
                $slug = Str::slug($name);
                CustomerBusiness::updateOrCreate(['slug' => $slug], [
                    'customer_id' => $owner->customer_id,
                    'business_name' => $name,
                    'business_description' => $about.' (Sample listing.)',
                    'business_phone_number' => '+44 20 7946 0'.str_pad((string) (100 + $added), 3, '0', STR_PAD_LEFT),
                    'business_address' => "{$city}, {$country}",
                    'city' => $city,
                    'country' => $country,
                    'business_email' => $slug.'@example.com',
                    'business_website' => 'https://worldwideadverts.info',
                    'business_owner' => 'Sample owner',
                    'business_category_slug' => $local,
                    'category_id' => $categoryId,
                    'business_logo' => "https://picsum.photos/seed/{$slug}-logo/300/300",
                    'cover_image' => "https://picsum.photos/seed/{$slug}/1200/500",
                    'status' => 'active',
                ]);
                $added++;
            }
        }

        $this->command?->info("{$added} sample business listings ready.");
    }
}
