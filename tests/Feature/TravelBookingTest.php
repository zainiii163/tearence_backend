<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\ResortsTravel;
use App\Models\TravelBooking;
use App\Services\BusinessFinanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Resorts & travel bookings (Clive, Oct 2026): businesses set their own prices,
 * guests request bookings, the business confirms them, confirmed bookings show in finances.
 */
class TravelBookingTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(array $attrs = []): Customer
    {
        return Customer::forceCreate(array_merge([
            'customer_uid' => Str::random(10),
            'first_name' => 'Test',
            'last_name' => 'Traveller',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ], $attrs));
    }

    private function listing(Customer $owner, array $attrs = []): ResortsTravel
    {
        return ResortsTravel::forceCreate(array_merge([
            'user_id' => $owner->customer_id,
            'title' => 'Harbour View B&B',
            'slug' => 'harbour-view-'.Str::random(6),
            'advert_type' => 'accommodation',
            'accommodation_type' => 'bnb',
            'country' => 'United Kingdom',
            'city' => 'Whitby',
            'description' => 'Sea view rooms and a cooked breakfast.',
            'contact_name' => 'Owner',
            'phone_number' => '+44 1947 000000',
            'email' => 'owner@example.test',
            'currency' => 'GBP',
            'is_active' => true,
        ], $attrs));
    }

    private function auth(Customer $customer): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($customer)];
    }

    private function bookingPayload(array $attrs = []): array
    {
        return array_merge([
            'guest_name' => 'Ann Guest',
            'guest_email' => 'ann@example.test',
            'guest_phone' => '+44 7000 000000',
        ], $attrs);
    }

    public function test_owner_sets_room_prices_and_headline_price_follows_cheapest(): void
    {
        $owner = $this->customer();
        $listing = $this->listing($owner);

        $this->putJson("/api/v1/resorts-travel/{$listing->id}/prices", [
            'price_options' => [
                ['label' => 'Double room', 'unit' => 'per_night', 'price' => 85, 'capacity' => 2, 'available' => 1],
                ['label' => 'Family room', 'unit' => 'per_night', 'price' => 120, 'capacity' => 4, 'min_nights' => 2],
            ],
        ], $this->auth($owner))
            ->assertOk()
            ->assertJsonPath('data.options.0.key', 'double-room')
            ->assertJsonPath('data.options.1.min_nights', 2);

        $this->assertSame('85.00', $listing->fresh()->price_per_night);

        $other = $this->customer();
        $this->putJson("/api/v1/resorts-travel/{$listing->id}/prices", ['price_options' => []], $this->auth($other))
            ->assertForbidden();
    }

    public function test_room_booking_is_priced_confirmed_and_blocks_the_dates(): void
    {
        $owner = $this->customer();
        $listing = $this->listing($owner, ['price_options' => [
            ['key' => 'double-room', 'label' => 'Double room', 'unit' => 'per_night', 'price' => 85, 'capacity' => 2, 'available' => 1],
        ]]);
        $guest = $this->customer();
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(13)->toDateString();

        $this->getJson("/api/v1/resorts-travel/{$listing->id}/quote?option_key=double-room&start_date={$checkIn}&end_date={$checkOut}&adults=2")
            ->assertOk()
            ->assertJsonPath('data.nights', 3)
            ->assertJsonPath('data.total_price', 255)
            ->assertJsonPath('data.available', true);

        $this->getJson("/api/v1/resorts-travel/{$listing->id}/quote?option_key=double-room&start_date={$checkIn}&end_date={$checkOut}&adults=3")
            ->assertUnprocessable();

        $bookingId = $this->postJson("/api/v1/resorts-travel/{$listing->id}/book", $this->bookingPayload([
            'option_key' => 'double-room', 'start_date' => $checkIn, 'end_date' => $checkOut, 'adults' => 2,
        ]), $this->auth($guest))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id');

        $this->assertTrue(CustomerNotification::where('customer_id', $owner->customer_id)->where('title', 'New booking request')->exists());

        $this->getJson('/api/v1/resorts-travel/received-bookings', $this->auth($owner))
            ->assertOk()
            ->assertJsonPath('summary.pending', 1)
            ->assertJsonPath('data.0.id', $bookingId);

        // Guests cannot confirm their own request.
        $this->patchJson("/api/v1/resorts-travel/bookings/{$bookingId}/status", ['status' => 'confirmed'], $this->auth($guest))
            ->assertForbidden();

        $this->patchJson("/api/v1/resorts-travel/bookings/{$bookingId}/status", ['status' => 'confirmed', 'owner_note' => 'See you soon'], $this->auth($owner))
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertTrue(CustomerNotification::where('customer_id', $guest->customer_id)->where('title', 'Booking confirmed')->exists());

        // The only double room is now taken for overlapping dates.
        $this->postJson("/api/v1/resorts-travel/{$listing->id}/book", $this->bookingPayload([
            'option_key' => 'double-room', 'start_date' => now()->addDays(12)->toDateString(), 'end_date' => now()->addDays(14)->toDateString(), 'adults' => 1,
        ]), $this->auth($this->customer()))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Fully booked for these dates.');

        // Back-to-back stays are fine.
        $this->getJson("/api/v1/resorts-travel/{$listing->id}/quote?option_key=double-room&start_date={$checkOut}&end_date=".now()->addDays(15)->toDateString())
            ->assertJsonPath('data.available', true);
    }

    public function test_tour_is_priced_per_person_with_child_rate_and_limited_places(): void
    {
        $owner = $this->customer(['user_type' => 'business', 'business_category' => 'resorts']);
        $tour = $this->listing($owner, [
            'title' => 'Whitby Abbey walking tour',
            'advert_type' => 'experience',
            'accommodation_type' => null,
            'experience_type' => 'tours',
            'price_options' => [
                ['key' => 'walking-tour', 'label' => 'Walking tour', 'unit' => 'per_person', 'price' => 45, 'child_price' => 25, 'available' => 4],
            ],
        ]);
        $date = now()->addDays(5)->toDateString();

        $this->getJson("/api/v1/resorts-travel/{$tour->id}/quote?start_date={$date}&adults=2&children=1")
            ->assertOk()
            ->assertJsonPath('data.total_price', 115)
            ->assertJsonPath('data.quantity', 3)
            ->assertJsonPath('data.remaining', 4);

        $booking = TravelBooking::forceCreate([
            'advert_id' => $tour->id, 'start_date' => $date, 'end_date' => $date, 'guests' => 3, 'quantity' => 3,
            'option_key' => 'walking-tour', 'guest_name' => 'Group', 'guest_email' => 'g@example.test', 'status' => 'confirmed',
            'total_price' => 115, 'currency' => 'GBP',
        ]);

        $this->getJson("/api/v1/resorts-travel/{$tour->id}/quote?start_date={$date}&adults=2")
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.remaining', 1);

        $finance = app(BusinessFinanceService::class)->forCustomer($owner->fresh())->build('resorts', 'all_time');
        $metrics = collect($finance['metrics'])->keyBy('key');
        $this->assertSame(1, $metrics['sales_count']['value']);
        $this->assertEquals(115, $metrics['gross_sales']['value']);
        $this->assertEquals(115, collect($finance['recent'])->firstWhere('booking_id', $booking->id)['amount']);
    }
}
