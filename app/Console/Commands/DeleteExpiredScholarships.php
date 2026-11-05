<?php

namespace App\Console\Commands;

use App\Models\VisaScholarship;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class DeleteExpiredScholarships extends Command
{
    protected $signature = 'scholarships:delete-expired';

    protected $description = 'Delete scholarships whose expiration date has passed';

    public function handle(): int
    {
        $count = 0;
        VisaScholarship::where('kind', 'scholarship')
            ->whereNotNull('deadline')
            ->where('deadline', '<', now()->toDateString())
            ->each(function (VisaScholarship $post) use (&$count) {
                if ($post->getRawOriginal('image')) {
                    Storage::disk('public')->delete($post->getRawOriginal('image'));
                }
                $post->delete();
                $count++;
            });
        $this->info("Deleted {$count} expired scholarship(s)");

        return 0;
    }
}
