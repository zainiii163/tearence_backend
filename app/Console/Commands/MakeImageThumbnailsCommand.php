<?php

namespace App\Console\Commands;

use App\Models\ImagesAdvert;
use App\Support\ImageThumbnail;
use Illuminate\Console\Command;

class MakeImageThumbnailsCommand extends Command
{
    protected $signature = 'images:make-thumbnails {--force : Redo thumbnails that already exist}';

    protected $description = 'Make small browse-grid copies of existing stock images';

    public function handle(): int
    {
        $made = $skipped = $failed = 0;
        ImagesAdvert::query()->where('media_type', '!=', 'video')->orWhereNull('media_type')->each(function ($image) use (&$made, &$skipped, &$failed) {
            if (! $image->main_image) {
                return;
            }
            $target = ImageThumbnail::pathFor($image->main_image);
            if (! $this->option('force') && \Storage::disk('public')->exists($target)) {
                $skipped++;
                return;
            }
            ImageThumbnail::make($image->main_image) ? $made++ : $failed++;
        });
        $this->info("Made {$made}, already had {$skipped}, failed {$failed}.");

        return self::SUCCESS;
    }
}
