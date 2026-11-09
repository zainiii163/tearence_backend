<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** B&B is offered in the travel posting form, so the public side needs it too. */
class BnbTravelCategoryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_bnb_category_is_listed_publicly(): void
    {
        $names = collect($this->getJson('/api/v1/resorts-travel-categories')->assertOk()->json('data'))->pluck('name');
        $this->assertTrue($names->contains('B&Bs & Guest Houses'));
    }

    public function test_adverts_can_be_filtered_by_bnb_type(): void
    {
        $this->getJson('/api/v1/resorts-travel?accommodation_type=bnb')->assertOk();
        $this->getJson('/api/v1/resorts-travel/advert-types')->assertOk()->assertJsonPath('data.accommodation.subtypes.bnb', 'B&B');
    }
}
