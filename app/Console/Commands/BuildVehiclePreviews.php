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
        $this->info('Prepared previews for '.$count.' vehicle images.');
        return self::SUCCESS;
    }
}
