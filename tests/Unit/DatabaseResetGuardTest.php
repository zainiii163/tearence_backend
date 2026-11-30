<?php

namespace Tests\Unit;

use Tests\TestCase;

class DatabaseResetGuardTest extends TestCase
{
    public function test_shared_development_database_is_rejected_before_reset_traits_run(): void
    {
        config(['database.default' => 'mysql', 'database.connections.mysql.database' => 'worldwideadverts']);
        $this->expectException(\RuntimeException::class);
        $this->guardDatabaseReset([\Illuminate\Foundation\Testing\RefreshDatabase::class => true]);
    }

    public function test_transactional_tests_can_use_the_shared_database(): void
    {
        config(['database.default' => 'mysql', 'database.connections.mysql.database' => 'worldwideadverts']);
        $this->guardDatabaseReset([\Illuminate\Foundation\Testing\DatabaseTransactions::class => true]);
        $this->addToAssertionCount(1);
    }

    public function test_reset_traits_can_use_a_dedicated_test_database(): void
    {
        config(['database.default' => 'mysql', 'database.connections.mysql.database' => 'worldwideadverts_test']);
        $this->guardDatabaseReset([\Illuminate\Foundation\Testing\RefreshDatabase::class => true]);
        $this->addToAssertionCount(1);
    }
}
