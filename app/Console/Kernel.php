<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Console\Commands\SendJobAlerts;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('vehicles:build-previews')->hourly()->withoutOverlapping();
        // Disable expired promo/listing windows (do not hard-delete at 21 days)
        $schedule->command('ads:disable-expired')
                ->daily()
                ->at('00:15')
                ->withoutOverlapping()
                ->runInBackground();

        // Free adverts 1 week, subscribers 30 days / until sold (members can renew)
        // Scholarships are removed once their expiration date has passed
        $schedule->command('scholarships:delete-expired')->daily()->at('00:40')->withoutOverlapping();

        $schedule->command('ads:expire-by-plan')
                ->daily()
                ->at('00:30')
                ->withoutOverlapping()
                ->runInBackground();

        // Hard-delete only very old inactive ads (90+ days) — after disable window
        $schedule->command('ads:delete-old 90')
                ->daily()
                ->at('01:00')
                ->withoutOverlapping()
                ->runInBackground();

        // Moderate harmful content - runs every 6 hours
        $schedule->command('ads:moderate-harmful --delete')
                ->everySixHours()
                ->withoutOverlapping()
                ->runInBackground();

        // Businesses must verify within 3 months, otherwise they become ordinary users
        $schedule->command('business-kyc:enforce')
                ->daily()
                ->at('07:00')
                ->withoutOverlapping()
                ->runInBackground();

        // Send job alerts - runs daily at 9 AM
        $schedule->command('jobs:send-alerts')
                ->daily()
                ->at('09:00')
                ->withoutOverlapping()
                ->runInBackground();

        // Remind users about expiring / ending promotions — daily 08:00
        $schedule->command('ads:send-expiry-reminders')
                ->daily()
                ->at('08:00')
                ->withoutOverlapping()
                ->runInBackground();

        // Daily advert totals per customer for the dashboard weekly views chart
        $schedule->command('dashboard:snapshot-stats')
                ->dailyAt('23:55')
                ->withoutOverlapping()
                ->runInBackground();

        // Traffic analytics retention (privacy window, default 90 days)
        $schedule->command('traffic:prune')
                ->dailyAt('02:10')
                ->withoutOverlapping()
                ->runInBackground();

        // Platform activity ledger retention (privacy window, default 180 days)
        $schedule->command('platform:prune-activity')
                ->dailyAt('02:20')
                ->withoutOverlapping()
                ->runInBackground();

        // Pay providers when the buyer has not responded within the review window
        $schedule->command('service-orders:release-delivered')
                ->hourly()
                ->withoutOverlapping()
                ->runInBackground();

        // Pay sellers when the buyer has not confirmed or disputed within the review window
        $schedule->command('marketplace:release-due')
                ->hourly()
                ->withoutOverlapping()
                ->runInBackground();

        // Advertiser lead nurture emails (day 2 / day 5)
        $schedule->command('advertiser-leads:process-follow-ups')
                ->everyFifteenMinutes()
                ->withoutOverlapping()
                ->runInBackground();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
