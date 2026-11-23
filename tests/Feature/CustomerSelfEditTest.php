<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** A member editing their own account must not be able to give themselves admin rights or change their account status. */
class CustomerSelfEditTest extends TestCase
{
    use DatabaseTransactions;

    public static function fields(): array
    {
        return [['role', 'admin'], ['role', 'super_admin'], ['is_super_admin', true], ['status', 'active']];
    }

    /** @dataProvider fields */
    public function test_member_cannot_set_admin_or_status_fields_on_themselves(string $field, $value): void
    {
        $me = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x'), 'status' => 'pending']);
        $before = $me->fresh()->only(['role', 'is_super_admin', 'status']);

        $this->putJson("/api/v1/customer/{$me->customer_id}", ['first_name' => 'Renamed', $field => $value], ['Authorization' => 'Bearer '.JWTAuth::fromUser($me)]);

        $after = $me->fresh();
        $this->assertFalse($after->isAdmin(), 'member became admin');
        $this->assertEquals($before, $after->only(['role', 'is_super_admin', 'status']));
    }

    public function test_admin_can_still_change_role_and_status_of_a_member(): void
    {
        $admin = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'A', 'last_name' => 'D', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x'), 'role' => 'admin']);
        $member = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);

        $this->putJson("/api/v1/customer/{$member->customer_id}", ['role' => 'admin', 'status' => 'inactive'], ['Authorization' => 'Bearer '.JWTAuth::fromUser($admin)])->assertSuccessful();

        $this->assertSame('admin', $member->fresh()->role);
        $this->assertSame('inactive', $member->fresh()->status);
    }
}
