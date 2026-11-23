<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Owners edit the content of their adverts; status, verification, promotion, expiry and counters stay with the platform. */
class AdvertEditFieldsTest extends TestCase
{
    use DatabaseTransactions;

    public static function kinds(): array
    {
        return [['sponsored'], ['events']];
    }

    /** @dataProvider kinds */
    public function test_owner_edit_changes_content_but_not_privileged_fields(string $kind): void
    {
        $o = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
        $now = now();
        $future = now()->addYear()->toDateTimeString();

        if ($kind === 'sponsored') {
            $id = DB::table('sponsored_adverts')->insertGetId(['title' => 'Old title', 'description' => 'd', 'advert_type' => 'product', 'country' => 'UK', 'city' => 'London', 'seller_name' => 'S', 'phone' => '1', 'email' => 'a@b.test', 'sponsorship_price' => 0, 'slug' => 'p-'.Str::random(8), 'created_by' => $o->customer_id, 'created_at' => $now, 'updated_at' => $now], 'sponsored_advert_id');
            [$table, $pk, $url] = ['sponsored_adverts', 'sponsored_advert_id', "/api/v1/sponsored-adverts/$id"];
            $forbidden = ['is_featured' => true, 'sponsorship_tier' => 'premium', 'views_count' => 99999, 'sort_order' => 1];
        } else {
            DB::table('users')->insert(['user_id' => $o->customer_id, 'user_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@users.test', 'password' => 'x']);
            $id = DB::table('events_venues_adverts')->insertGetId(['user_id' => $o->customer_id, 'title' => 'Old title', 'slug' => 'p-'.Str::random(8), 'description' => 'd', 'country' => 'UK', 'city' => 'London', 'contact_name' => 'C', 'email' => 'a@b.test', 'created_at' => $now, 'updated_at' => $now]);
            [$table, $pk, $url] = ['events_venues_adverts', 'id', "/api/v1/events-venues/$id"];
            $forbidden = ['is_verified' => true, 'status' => 'approved', 'promotion_tier' => 'featured', 'promotion_expires' => $future, 'expires_at' => $future, 'views_count' => 99999];
        }
        $before = (array) DB::table($table)->where($pk, $id)->first();

        $this->putJson($url, ['title' => 'New title'] + $forbidden, ['Authorization' => 'Bearer '.JWTAuth::fromUser($o)])->assertOk();

        $after = (array) DB::table($table)->where($pk, $id)->first();
        $this->assertSame('New title', $after['title']);
        foreach (array_keys($forbidden) as $field) {
            $this->assertEquals($before[$field], $after[$field], "{$field} must not be changed by the owner");
        }
    }
}
