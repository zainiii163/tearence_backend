<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Older public endpoints answer with data or an empty list, never a server error. */
class LegacyEndpointsRespondTest extends TestCase
{
    use DatabaseTransactions;

    public function test_classified_categories_list_loads(): void
    {
        $res = $this->getJson('/api/v1/classified')->assertOk();
        $this->assertIsArray($res->json('data.items'));
    }

    public function test_search_suggestions_load(): void
    {
        $this->getJson('/api/v1/search/suggestions?q=car')->assertOk()->assertJsonPath('success', true)->assertJsonStructure(['data' => ['services', 'categories', 'providers']]);
    }

    public function test_saved_ads_list_is_empty_when_the_old_table_is_missing(): void
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('listing_favorite')) {
            $this->markTestSkipped('The old saved-ads table exists on this database.');
        }

        $this->getJson('/api/v1/listing-favorite')->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('data.items', []);
    }
}
