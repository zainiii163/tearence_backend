<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Advertisers can edit and delete their own banner ads; other members are refused. */
class BannerAdOwnerTest extends TestCase
{
    use DatabaseTransactions;

    public static function cases(): array
    {
        return [
            'owner edits' => ['owner', 'put', 200],
            'stranger edits' => ['stranger', 'put', 403],
            'owner deletes' => ['owner', 'delete', 200],
            'stranger deletes' => ['stranger', 'delete', 403],
        ];
    }

    /** @dataProvider cases */
    public function test_banner_ad_edit_and_delete_access(string $who, string $verb, int $expected): void
    {
        $categoryId = DB::table('banner_categories')->value('id');
        if (! $categoryId) {
            $this->markTestSkipped('No banner category on this database.');
        }
        $make = fn () => Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
        [$owner, $stranger] = [$make(), $make()];
        // banner_ads.user_id points at users.user_id, so the owner needs a matching users row
        DB::table('users')->insert(['user_id' => $owner->customer_id, 'user_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@users.test', 'password' => 'x']);
        $id = DB::table('banner_ads')->insertGetId([
            'user_id' => $owner->customer_id, 'title' => 'Old title', 'slug' => 'b-'.Str::random(8), 'business_name' => 'Biz', 'email' => 'a@b.test',
            'banner_size' => '728x90', 'banner_image' => 'x.png', 'destination_link' => 'https://example.com', 'banner_category_id' => $categoryId, 'country' => 'UK',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($who === 'owner' ? $owner : $stranger)];

        $res = $verb === 'put'
            ? $this->putJson("/api/v1/banner-ads/$id", ['title' => 'New title'], $headers)
            : $this->deleteJson("/api/v1/banner-ads/$id", [], $headers);

        $res->assertStatus($expected);
    }

    public function test_owner_edit_does_not_change_promotion_verification_or_status(): void
    {
        $categoryId = DB::table('banner_categories')->value('id');
        if (! $categoryId) {
            $this->markTestSkipped('No banner category on this database.');
        }
        $owner = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
        DB::table('users')->insert(['user_id' => $owner->customer_id, 'user_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@users.test', 'password' => 'x']);
        $id = DB::table('banner_ads')->insertGetId([
            'user_id' => $owner->customer_id, 'title' => 'Old title', 'slug' => 'b-'.Str::random(8), 'business_name' => 'Biz', 'email' => 'a@b.test',
            'banner_size' => '728x90', 'banner_image' => 'x.png', 'destination_link' => 'https://example.com', 'banner_category_id' => $categoryId, 'country' => 'UK',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = (array) DB::table('banner_ads')->find($id);
        $forbidden = ['is_verified_business' => true, 'views_count' => 99999, 'promotion_tier' => 'featured', 'promotion_price' => 0, 'status' => 'active', 'promotion_start' => '2026-12-01', 'promotion_end' => '2027-12-01'];

        $this->putJson("/api/v1/banner-ads/$id", ['title' => 'New title'] + $forbidden, ['Authorization' => 'Bearer '.JWTAuth::fromUser($owner)])->assertOk();

        $after = (array) DB::table('banner_ads')->find($id);
        $this->assertSame('New title', $after['title']);
        foreach (array_keys($forbidden) as $field) {
            $this->assertEquals($before[$field], $after[$field], "{$field} must not be changed by the owner");
        }
    }
}
