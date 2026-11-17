<?php

namespace Tests\Feature;

use App\Models\ClassifiedAd;
use Database\Seeders\ClassifiedsDemoSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** The starter notices show on the public Classifieds board and re-running does not duplicate them. */
class ClassifiedsDemoSeederTest extends TestCase
{
    use DatabaseTransactions;

    public function test_demo_notices_are_live_and_not_duplicated(): void
    {
        if (! \App\Models\CustomerBusiness::where('business_name', 'MGNIT GAMING LTD')->exists()) {
            $this->markTestSkipped('The three businesses are not in the local database.');
        }

        $this->seed(ClassifiedsDemoSeeder::class);
        $first = ClassifiedAd::live()->count();
        $this->seed(ClassifiedsDemoSeeder::class);
        $this->assertSame($first, ClassifiedAd::live()->count());

        $res = $this->getJson('/api/v1/classified-ads');
        $res->assertOk();
        $titles = collect($res->json('data'))->pluck('title');
        $this->assertTrue($titles->contains('Play free online games at mgnitgaming.com'));
    }
}
