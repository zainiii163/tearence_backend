<?php

namespace Tests\Feature;

use App\Helpers\CommunityAuthHelper;
use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Social Hub posts show the name of the linked users row, so a renamed member must be renamed there too. */
class CustomerNameSyncTest extends TestCase
{
    use DatabaseTransactions;

    private function member(string $first, string $last): Customer
    {
        return Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => $first, 'last_name' => $last, 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
    }

    public function test_renaming_a_member_updates_the_name_shown_on_their_posts(): void
    {
        $me = $this->member('Marketing & Editing Services', 'Shihab');
        $userId = CommunityAuthHelper::usersUserId($me);
        $this->assertSame('Marketing & Editing Services', DB::table('users')->where('user_id', $userId)->value('first_name'));

        $this->putJson("/api/v1/customer/{$me->customer_id}", ['first_name' => 'Md', 'last_name' => 'Shihab'], ['Authorization' => 'Bearer '.JWTAuth::fromUser($me)])->assertSuccessful();

        $row = DB::table('users')->where('user_id', $userId)->first();
        $this->assertSame('Md', $row->first_name);
        $this->assertSame('Shihab', $row->last_name);
    }

    public function test_placeholder_listing_owner_row_is_renamed_too(): void
    {
        $me = $this->member('Old', 'Name');
        DB::table('users')->insert(['user_id' => $me->customer_id, 'user_uid' => Str::random(13), 'first_name' => 'Old', 'last_name' => 'Name', 'email' => 'listing-owner-'.$me->customer_id.'@users.worldwideadverts.invalid', 'password' => bcrypt('x')]);

        $me->update(['first_name' => 'New']);

        $this->assertSame('New', DB::table('users')->where('user_id', $me->customer_id)->value('first_name'));
    }

    public function test_changing_something_else_leaves_a_different_users_name_alone(): void
    {
        $me = $this->member('Real', 'Person');
        $userId = CommunityAuthHelper::usersUserId($me);
        DB::table('users')->where('user_id', $userId)->update(['first_name' => 'Staff']);

        $me->update(['phone' => '123456']);

        $this->assertSame('Staff', DB::table('users')->where('user_id', $userId)->value('first_name'));
    }
}
