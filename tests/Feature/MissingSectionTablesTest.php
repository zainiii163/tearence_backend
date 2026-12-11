<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** API log, Dec 2026: old sections whose tables are missing answered with a 500. */
class MissingSectionTablesTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['campaign', 'donor', 'affiliate_programs'] as $table) {
            Cache::forget('table_exists:'.$table);
        }
        parent::tearDown();
    }

    public function test_sections_without_a_table_answer_empty_instead_of_500(): void
    {
        foreach (['campaign' => '/api/v1/campaign', 'donor' => '/api/v1/donor', 'affiliate_programs' => '/api/v1/affiliate-programs'] as $table => $url) {
            Cache::put('table_exists:'.$table, false, 60);
            $this->getJson($url)->assertOk()->assertJson(['success' => true, 'data' => []]);
        }

        $this->postJson('/api/v1/donor', ['name' => 'x'])->assertNotFound();
    }
}
