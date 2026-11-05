<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class BusinessDepartmentsTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => 'Dee', 'last_name' => 'Pt',
            'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('secret'),
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function business(Customer $owner): CustomerBusiness
    {
        return CustomerBusiness::forceCreate([
            'customer_id' => $owner->customer_id, 'business_name' => 'ZZ Dept Ltd', 'business_phone_number' => '000',
            'business_address' => 'Test street', 'business_email' => 'biz-'.Str::random(5).'@example.test',
            'slug' => 'zz-dept-'.Str::random(6), 'status' => 'active',
        ]);
    }

    public function test_employee_only_gets_the_areas_the_owner_chose(): void
    {
        $owner = $this->customer();
        $emp = $this->customer();
        $biz = $this->business($owner);

        $this->postJson("/api/v1/business/{$biz->id}/members", [
            'email' => $emp->email, 'role' => 'employee',
            'permissions' => ['hr' => ['leave' => 'edit', 'payroll' => 'none', 'sick_leave' => 'view']],
        ], $this->auth($owner))->assertCreated();

        // Owner sees all departments
        $this->assertCount(12, $this->getJson("/api/v1/business/{$biz->id}/departments", $this->auth($owner))->json('data.departments'));

        // The employee sees only HR, without payroll
        $depts = $this->getJson("/api/v1/business/{$biz->id}/departments", $this->auth($emp))->assertOk()->json('data.departments');
        $this->assertSame(['hr'], array_column($depts, 'key'));
        $areas = collect($this->getJson("/api/v1/business/{$biz->id}/departments/hr", $this->auth($emp))->assertOk()->json('data.areas'))->pluck('access', 'key');
        $this->assertSame(['leave' => 'edit', 'sick_leave' => 'view'], $areas->all());
        $this->getJson("/api/v1/business/{$biz->id}/departments/it", $this->auth($emp))->assertForbidden();
        $this->getJson("/api/v1/business/{$biz->id}/departments/hr/payroll/records", $this->auth($emp))->assertForbidden();

        // Edit works in leave, view-only blocks writes in sick leave
        $this->postJson("/api/v1/business/{$biz->id}/departments/hr/leave/records", ['title' => 'Annual leave plan'], $this->auth($emp))->assertCreated();
        $this->postJson("/api/v1/business/{$biz->id}/departments/hr/sick_leave/records", ['title' => 'x'], $this->auth($emp))->assertForbidden();
        $this->getJson("/api/v1/business/{$biz->id}/departments/hr/sick_leave/records", $this->auth($emp))->assertOk();

        // Department page lists the people in it
        $people = $this->getJson("/api/v1/business/{$biz->id}/departments/hr", $this->auth($owner))->json('data.people');
        $this->assertCount(2, $people);
    }

    public function test_manager_defaults_to_edit_everywhere_and_owner_can_limit_it(): void
    {
        $owner = $this->customer();
        $mgr = $this->customer();
        $biz = $this->business($owner);

        $id = $this->postJson("/api/v1/business/{$biz->id}/members", ['email' => $mgr->email, 'role' => 'manager'], $this->auth($owner))
            ->assertCreated()->json('data.staff_id');
        $this->assertCount(12, $this->getJson("/api/v1/business/{$biz->id}/departments", $this->auth($mgr))->json('data.departments'));

        // Manager may not touch IT
        $perms = \App\Support\DepartmentAccess::defaultsFor('manager');
        foreach ($perms['it'] as $a => $_) {
            $perms['it'][$a] = 'none';
        }
        $this->putJson("/api/v1/business/{$biz->id}/members/{$id}", ['permissions' => $perms], $this->auth($owner))->assertOk();
        $keys = array_column($this->getJson("/api/v1/business/{$biz->id}/departments", $this->auth($mgr))->json('data.departments'), 'key');
        $this->assertNotContains('it', $keys);
        $this->assertCount(11, $keys);

        // A stranger sees nothing
        $this->getJson("/api/v1/business/{$biz->id}/departments", $this->auth($this->customer()))->assertForbidden();
    }
}
