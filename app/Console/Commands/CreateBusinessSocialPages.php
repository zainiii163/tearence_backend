<?php

namespace App\Console\Commands;

use App\Models\CustomerBusiness;
use App\Services\SocialPageService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Create a Social Hub page for every active business that does not have one yet.
 */
class CreateBusinessSocialPages extends Command
{
    protected $signature = 'social:create-business-pages {--dry-run : List what would be created}';

    protected $description = 'Create Social Hub pages for active businesses (owner becomes page admin)';

    public function handle(SocialPageService $pages): int
    {
        $created = 0;
        $existing = 0;

        CustomerBusiness::query()
            ->where('status', 'active')
            ->orderBy('id')
            ->each(function (CustomerBusiness $business) use ($pages, &$created, &$existing) {
                if ($this->option('dry-run')) {
                    $this->line(" - {$business->id} {$business->business_name}");

                    return;
                }
                try {
                    [$page, $isNew] = $pages->ensureBusinessPage($business);
                    $isNew ? $created++ : $existing++;
                    if ($isNew) {
                        $this->line(" + {$page->name} (/community/{$page->slug})");
                    }
                } catch (Throwable $e) {
                    $this->warn(" ! {$business->business_name}: {$e->getMessage()}");
                }
            });

        $this->info("Pages created: {$created}, already existed: {$existing}");

        return self::SUCCESS;
    }
}
