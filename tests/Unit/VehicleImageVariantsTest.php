<?php

namespace Tests\Unit;

use App\Services\VehicleImageVariants;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VehicleImageVariantsTest extends TestCase
{
    public function test_local_previews_preserve_original_and_follow_source_updates(): void
    {
        config(['filesystems.disks.public.url' => 'https://api.example.test/storage']);
        Storage::fake('public');
        $disk = Storage::disk('public');
        $image = imagecreatetruecolor(1200, 800);
        ob_start(); imagejpeg($image); $original = ob_get_clean(); imagedestroy($image);
        $disk->put('vehicles/test.jpg', $original);
        $service = new VehicleImageVariants;
        $url = $disk->url('vehicles/test.jpg');
        $this->assertSame([], $service->variants($url));
        $variants = $service->variants($url, true);
        $this->assertCount(3, $variants);
        $this->assertSame($original, $disk->get('vehicles/test.jpg'));
        foreach ($variants as $width => $variant) {
            $path = substr($variant, strlen(rtrim($disk->url(''), '/').'/'));
            $info = getimagesize($disk->path($path));
            $this->assertSame($width, $info[0]);
            $this->assertSame(IMAGETYPE_WEBP, $info[2]);
        }
        $this->assertSame($variants, $service->variants($url));
        $this->assertSame($variants, $service->variants('vehicles/test.jpg'));
        $vehicle = new \App\Models\Vehicle(['main_image' => 'vehicles/test.jpg']);
        $vehicle->setRelation('user', null);
        $payload = (new \App\Http\Resources\VehicleResource($vehicle))->response()->getData(true);
        $this->assertSame($variants[480], $payload['data']['gallery_variants'][$url][480]);
        $disk->put('vehicles/test.jpg', $original.'updated');
        clearstatcache();
        $this->assertSame([], $service->variants($url));
        $this->assertSame([], $service->variants('https://external.example/image.jpg', true));
        $this->assertSame([], $service->variants($disk->url('../private.jpg'), true));
    }
}
