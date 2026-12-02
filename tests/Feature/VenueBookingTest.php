<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\EventsVenuesAdvert;
use App\Models\VenueBooking;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Venue booking requests: a guest asks for a date, the owner confirms or declines.
 */
class VenueBookingTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x'),
            'email_verified_at' => now(),
        ]);
    }

    private function auth(Customer $c): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function venue(Customer $owner, int $capacity = 100): EventsVenuesAdvert
    {
        \App\Support\LinkedUserRow::ensure((int) $owner->customer_id);
        $id = DB::table('events_venues_adverts')->insertGetId([
            'title' => 'Hall '.Str::random(5), 'slug' => 'hall-'.Str::random(8), 'advert_type' => 'venue',
            'country' => 'United Kingdom', 'city' => 'London', 'capacity' => $capacity, 'description' => 'x',
            'contact_name' => 'Owner', 'email' => 'venue@example.test', 'user_id' => $owner->customer_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return EventsVenuesAdvert::findOrFail($id);
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'contact_name' => 'Guest One', 'contact_email' => 'guest@example.test', 'contact_phone' => '+441234',
            'event_type' => 'Wedding', 'event_date' => now()->addDays(20)->toDateString(), 'guests' => 60,
        ];
    }

    public function test_guest_requests_a_booking_and_owner_confirms_it(): void
    {
        $owner = $this->customer();
        $guest = $this->customer();
        $venue = $this->venue($owner);

        $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload())->assertUnauthorized();

        $res = $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload(), $this->auth($guest))->assertCreated();
        $id = $res->json('data.id');
        $this->assertSame('pending', VenueBooking::find($id)->status);

        $this->getJson('/api/v1/events-venues/bookings/received', $this->auth($owner))
            ->assertOk()->assertJsonPath('summary.pending', 1)->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/events-venues/bookings/mine', $this->auth($guest))->assertOk()->assertJsonCount(1, 'data');

        // Only the owner can confirm
        $this->patchJson("/api/v1/events-venues/bookings/{$id}/status", ['status' => 'confirmed'], $this->auth($guest))->assertForbidden();
        $this->patchJson("/api/v1/events-venues/bookings/{$id}/status", ['status' => 'confirmed'], $this->auth($owner))
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_cannot_book_own_venue_over_capacity_or_a_taken_date(): void
    {
        $owner = $this->customer();
        $guest = $this->customer();
        $other = $this->customer();
        $venue = $this->venue($owner, 50);

        $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload(['guests' => 10]), $this->auth($owner))->assertStatus(422);
        $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload(['guests' => 80]), $this->auth($guest))->assertStatus(422);

        $first = $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload(['guests' => 40]), $this->auth($guest))->assertCreated();
        $this->patchJson('/api/v1/events-venues/bookings/'.$first->json('data.id').'/status', ['status' => 'confirmed'], $this->auth($owner))->assertOk();

        // Date is now taken
        $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload(['guests' => 20]), $this->auth($other))->assertStatus(422);
        // Past dates are refused
        $this->postJson("/api/v1/events-venues/{$venue->id}/book", $this->payload(['event_date' => now()->subDay()->toDateString()]), $this->auth($other))->assertStatus(422);
    }

    public function test_customer_without_a_users_row_gets_one(): void
    {
        $c = $this->customer();
        $this->assertFalse(DB::table('users')->where('user_id', $c->customer_id)->exists());
        $this->assertSame((int) $c->customer_id, \App\Support\LinkedUserRow::ensure((int) $c->customer_id));
        $this->assertTrue(DB::table('users')->where('user_id', $c->customer_id)->exists());
        // Running it again changes nothing
        \App\Support\LinkedUserRow::ensure((int) $c->customer_id);
        $this->assertSame(1, DB::table('users')->where('user_id', $c->customer_id)->count());
    }

    public function test_property_and_travel_options_include_the_new_types(): void
    {
        $this->assertArrayHasKey('bed_and_breakfast', \App\Models\Property::getPropertyTypes());
        $this->assertSame('Rent / Hire', \App\Models\Property::getCategories()['rent']);

        $data = $this->getJson('/api/v1/resorts-travel/advert-types')->assertOk()->json('data');
        $this->assertArrayHasKey('bnb', $data['accommodation']['subtypes']);
        $this->assertArrayHasKey('airport_pickup', $data['transport']['subtypes']);
        $this->assertArrayHasKey('guided_tours', $data['experience']['subtypes']);
    }
}
