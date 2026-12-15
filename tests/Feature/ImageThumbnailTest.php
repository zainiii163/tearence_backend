<?php

namespace Tests\Feature;

use App\Models\ImagesAdvert;
use App\Support\ImageThumbnail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageThumbnailTest extends TestCase
{
    public function test_a_small_copy_is_made_and_used_for_lists(): void
    {
        Storage::fake('public');
        $img = imagecreatetruecolor(2000, 1500);
        ob_start();
        imagejpeg($img);
        Storage::disk('public')->put('images/big.jpg', ob_get_clean());

        $thumb = ImageThumbnail::make('images/big.jpg');

        $this->assertSame('images/thumbs/big.jpg', $thumb);
        $size = getimagesizefromstring(Storage::disk('public')->get($thumb));
        $this->assertSame(640, $size[0]);
        $this->assertSame(480, $size[1]);
        $this->assertLessThan(strlen(Storage::disk('public')->get('images/big.jpg')), strlen(Storage::disk('public')->get($thumb)) + 1);

        $image = new ImagesAdvert(['main_image' => 'images/big.jpg', 'thumbnail' => 'images/big.jpg']);
        $this->assertStringEndsWith('storage/images/thumbs/big.jpg', $image->thumbnail_url);
    }

    public function test_without_a_small_copy_the_full_image_is_used(): void
    {
        Storage::fake('public');
        $image = new ImagesAdvert(['main_image' => 'images/none.jpg']);
        $this->assertStringEndsWith('storage/images/none.jpg', $image->thumbnail_url);
        $this->assertNull(ImageThumbnail::make('images/none.jpg'));
    }
}
