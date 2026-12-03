<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The sample-data command must never write on a dry run, and must refuse a weak password.
 */
class SampleDashboardDataTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dry_run_writes_nothing(): void
    {
        $before = [DB::table('customer')->count(), DB::table('services')->count(), DB::table('vehicles')->count()];

        $this->artisan('samples:dashboard-data', ['--dry-run' => true, '--email' => 'dry-run-check@worldwideadverts.info'])->assertExitCode(0);

        $this->assertSame($before, [DB::table('customer')->count(), DB::table('services')->count(), DB::table('vehicles')->count()]);
        $this->assertFalse(DB::table('customer')->where('email', 'dry-run-check@worldwideadverts.info')->exists());
    }

    public function test_a_short_password_is_refused_and_nothing_is_created(): void
    {
        $this->artisan('samples:dashboard-data', ['--email' => 'weak-pass-check@worldwideadverts.info', '--password' => 'short'])->assertExitCode(1);

        $this->assertFalse(DB::table('customer')->where('email', 'weak-pass-check@worldwideadverts.info')->exists());
    }

    public function test_cleanup_with_nothing_to_remove_is_harmless(): void
    {
        $this->artisan('samples:dashboard-data', ['--cleanup' => true, '--email' => 'never-seeded@worldwideadverts.info'])->assertExitCode(0);
    }
}
