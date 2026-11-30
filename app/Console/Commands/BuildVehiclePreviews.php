<?php

namespace App\Console\Commands;

use App\Models\Vehicle;
use App\Services\VehicleImageVariants;
use Illuminate\Console\Command;

class BuildVehiclePreviews extends Command
{
    protected $signature = 'vehicles:build-previews';
    protected $description = 'Build smaller vehicle gallery copies without changing originals';

    public function handle(VehicleImageVariants $images): int
    {
        $count = 0;
        foreach (Vehicle::query()->cursor() as $vehicle) {
            foreach (array_filter([$vehicle->main_image_url, ...$vehicle->additional_images_urls]) as $url) {
                if ($images->variants($url, true)) { $count++; }
            }
        }
        // Detail-page recommendations can otherwise compete with the main photo.
        $feed = app(\App\Services\CrossPromotionFeedService::class);
        for ($page = 1; ; $page++) {
            $batch = $feed->feed('featured', ['per_page' => 50, 'page' => $page]);
            foreach ($batch['data'] as $row) {
                if ($images->variants($row['image'] ?? null, true)) { $count++; }
            }
            if ($page >= $batch['last_page']) { break; }
        }
        $this->info('Prepared previews for '.$count.' vehicle images.');
        return self::SUCCESS;
    }
}
