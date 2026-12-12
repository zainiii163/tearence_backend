<?php

namespace Tests\Feature;

use App\Helpers\MediaUrlHelper;
use App\Http\Controllers\Api\MarketplaceHubController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketplaceHubImagesTest extends TestCase
{
    use DatabaseTransactions;

    private function usable(string $url): bool
    {
        $method = new \ReflectionMethod(MarketplaceHubController::class, 'isUsableImageUrl');
        $method->setAccessible(true);

        return $method->invoke(new MarketplaceHubController(), $url);
    }

    public function test_stock_image_paths_point_at_the_storage_folder_when_the_file_is_there(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('images/client-stock/photo-a.jpeg', 'x');

        $this->assertStringContainsString('/storage/images/client-stock/photo-a.jpeg', MediaUrlHelper::resolve('images/client-stock/photo-a.jpeg'));
        $this->assertStringNotContainsString('/storage/', MediaUrlHelper::resolve('images/client-stock/photo-missing.jpeg'));
    }

    public function test_tiles_skip_missing_uploads_and_links_that_are_not_pictures(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('banners/real.jpg', 'x');
        $base = rtrim(MediaUrlHelper::publicBaseUrl(), '/');

        $this->assertTrue($this->usable($base.'/storage/banners/real.jpg'));
        $this->assertFalse($this->usable($base.'/storage/banners/gone.jpg'));
        $this->assertFalse($this->usable($base.'/images/client-stock/gone.jpeg'));
        $this->assertFalse($this->usable('https://www.pili.org.au'));
        $this->assertFalse($this->usable($base.'/storage/food-delivery-banner.mp4'));
        $this->assertFalse($this->usable($base.'/storage/cloud-computing-banner.zip'));
        $this->assertTrue($this->usable('https://images.unsplash.com/photo-1559526324-4b87b5e36e44?auto=format&fit=crop&w=800&q=80'));
        $this->assertTrue($this->usable('https://cdn.example.org/pictures/item.webp'));
    }

    public function test_hub_list_only_sends_pictures_that_exist(): void
    {
        Storage::fake('public');
        $base = rtrim(MediaUrlHelper::publicBaseUrl(), '/');

        $items = $this->getJson('/api/v1/marketplace-hubs')->assertOk()->json('data.items');

        $this->assertNotEmpty($items);
        foreach ($items as $hub) {
            $this->assertNotEmpty($hub['images'], $hub['slug']);
            foreach ($hub['images'] as $url) {
                $this->assertFalse(str_starts_with($url, $base.'/storage/'), $hub['slug'].' sent a missing upload: '.$url);
                $this->assertStringNotContainsString('photo-1633158829585', $url);
            }
        }
    }
}
