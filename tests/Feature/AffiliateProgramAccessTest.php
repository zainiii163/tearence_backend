<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Reporting a sale for an affiliate program needs a login (the program owner), never a public call. */
class AffiliateProgramAccessTest extends TestCase
{
    public function test_guests_cannot_record_a_conversion(): void
    {
        $this->postJson('/api/v1/affiliate-programs/record-conversion', [
            'program_id' => 1, 'click_id' => 1, 'amount' => 1000,
            'conversion_type' => 'sale', 'product_name' => 'Fake sale',
        ])->assertUnauthorized();
    }
}
