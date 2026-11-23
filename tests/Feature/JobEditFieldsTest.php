<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Employers edit the content of their vacancy; verification, promotion, status, expiry and counters stay with the platform. */
class JobEditFieldsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_edit_changes_content_but_not_privileged_fields(): void
    {
        $categoryId = DB::table('job_categories')->value('id');
        if (! $categoryId) {
            $this->markTestSkipped('No job category on this database.');
        }
        $owner = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'T', 'last_name' => 'U', 'email' => Str::random(8).'@example.test', 'password_hash' => bcrypt('x')]);
        $job = Job::forceCreate([
            'user_id' => $owner->customer_id, 'category_id' => $categoryId, 'title' => 'Old title', 'slug' => 'vacancy-'.Str::random(10),
            'description' => 'Test vacancy', 'company_name' => 'Test Co', 'application_email' => 'jobs@example.test',
            'work_type' => 'full_time', 'experience_level' => 'mid', 'country' => 'UK', 'city' => 'London',
        ]);
        $forbidden = ['verified_employer' => true, 'is_verified_employer' => true, 'promotion_type' => 'featured', 'promotion_expires_at' => now()->addYear()->toDateTimeString(), 'expires_at' => now()->addYear()->toDateTimeString(), 'views_count' => 99999, 'views' => 99999, 'status' => 'published', 'user_id' => 999999];
        $before = DB::table('jobs')->where('id', $job->id)->first();

        $res = $this->putJson("/api/v1/jobs/{$job->id}", ['title' => 'New title'] + $forbidden, ['Authorization' => 'Bearer '.JWTAuth::fromUser($owner)]);

        $after = DB::table('jobs')->where('id', $job->id)->first();
        $changed = [];
        foreach (array_keys($forbidden) as $f) {
            if (isset($before->$f) || isset($after->$f)) {
                if ((string) ($before->$f ?? '') !== (string) ($after->$f ?? '')) {
                    $changed[] = $f;
                }
            }
        }
        $res->assertOk();
        $this->assertSame('New title', $after->title);
        $this->assertSame([], $changed, 'owner changed platform-controlled fields');
    }
}
