<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Stores, listings and banners can be changed or deleted only by their owner or an admin; categories only by an admin. */
class LegacyRecordOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    public static function cases(): array
    {
        return [
            'stranger deletes store' => ['store', 'delete', 'stranger', 403],
            'owner deletes store' => ['store', 'delete', 'owner', 200],
            'stranger edits store' => ['store', 'put', 'stranger', 403],
            'stranger edits listing' => ['listing', 'put', 'stranger', 403],
            'stranger deletes listing' => ['listing', 'delete', 'stranger', 403],
            'owner deletes listing' => ['listing', 'delete', 'owner', 200],
            'stranger deletes banner' => ['banner', 'delete', 'stranger', 403],
            'owner deletes banner' => ['banner', 'delete', 'owner', 200],
            'stranger edits banner' => ['banner', 'put', 'stranger', 403],
            'member deletes category' => ['category', 'delete', 'stranger', 403],
            'member edits category' => ['category', 'put', 'stranger', 403],
        ];
    }

    /** @dataProvider cases */
    public function test_only_owner_or_admin_can_change(string $what, string $verb, string $who, int $expected): void
    {
        $mk = fn () => Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
        [$owner, $stranger] = [$mk(), $mk()];
        $oid = $owner->customer_id;

        switch ($what) {
            case 'store':
                $id = DB::table('customer_store')->insertGetId(['customer_id' => $oid, 'slug' => 's-'.Str::random(6), 'store_name' => 'Mine', 'company_name' => 'Mine Ltd', 'company_no' => '1'], 'store_id');
                $payload = ['store_name' => 'Hijacked', 'company_name' => 'X', 'company_no' => '2']; break;
            case 'listing':
                $id = DB::table('listing')->insertGetId(['customer_id' => $oid, 'title' => 'Mine'], 'listing_id');
                $payload = ['title' => 'Hijacked']; break;
            case 'banner':
                $id = DB::table('banner')->insertGetId(['user_id' => $oid, 'title' => 'Mine', 'banner_size' => '728x90', 'url_link' => 'x', 'destination_url' => 'https://example.com', 'country' => 'UK', 'city' => 'London']);
                $payload = ['title' => 'Hijacked', 'url_link' => 'x']; break;
            default:
                $id = DB::table('category')->insertGetId(['name' => 'Probe '.Str::random(4)], 'category_id');
                $payload = ['name' => 'Hijacked'];
        }
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($who === 'owner' ? $owner : $stranger)];
        $url = "/api/v1/$what/$id";

        $res = $verb === 'put' ? $this->putJson($url, $payload, $headers) : $this->deleteJson($url, [], $headers);

        $res->assertStatus($expected);
        $table = $what === 'store' ? 'customer_store' : $what;
        $pk = ['store' => 'store_id', 'listing' => 'listing_id', 'banner' => 'id', 'category' => 'category_id'][$what];
        $exists = DB::table($table)->where($pk, $id)->exists();
        $this->assertSame($expected === 200 && $verb === 'delete' ? false : true, $exists);
    }
}
