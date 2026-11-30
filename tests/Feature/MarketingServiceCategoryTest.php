<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketingServiceCategoryTest extends TestCase
{
    use DatabaseTransactions;

    private function runMigration(): void
    {
        $migration = require base_path('database/migrations/2026_11_30_100000_add_marketing_service_category.php');
        $migration->up();
    }

    public function test_marketing_group_is_added_with_children_and_is_listed_publicly(): void
    {
        if (! Schema::hasTable('service_categories')) {
            $this->markTestSkipped('service_categories table missing');
        }

        $this->runMigration();
        $this->runMigration(); // running twice must not duplicate anything

        $this->assertSame(1, DB::table('service_categories')->where('slug', 'marketing')->count());
        $group = DB::table('service_categories')->where('slug', 'marketing')->first();
        $this->assertNull($group->parent_id);
        $this->assertSame(1, (int) $group->is_active);
        $this->assertSame(6, DB::table('service_categories')->where('parent_id', $group->id)->count());

        $response = $this->getJson('/api/v1/services/categories')->assertOk();
        $slugs = collect($response->json('data.groups') ?? $response->json('groups') ?? [])->pluck('slug');
        $this->assertTrue($slugs->contains('marketing'), 'marketing missing from API: '.$slugs->implode(','));
    }
}
