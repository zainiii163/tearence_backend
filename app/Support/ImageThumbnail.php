<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Small copies of stock images for the browse grid, so phones do not download the full-size photo.
 * A copy of images/abc.jpg is kept at images/thumbs/abc.jpg (about 640 px wide).
 */
class ImageThumbnail
{
    public const WIDTH = 640;

    public static function pathFor(string $path): string
    {
        return 'images/thumbs/'.pathinfo($path, PATHINFO_FILENAME).'.jpg';
    }

    /** Make the small copy of a stored image. Returns its path, or null when it could not be made. */
    public static function make(string $path, string $disk = 'public'): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $source = @imagecreatefromstring((string) Storage::disk($disk)->get($path));
        if (! $source) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $newWidth = min(self::WIDTH, $width);
        $newHeight = max(1, (int) round($height * $newWidth / $width));

        $thumb = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255)); // flat white behind transparent PNGs
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagejpeg($thumb, null, 78);
        $jpeg = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($thumb);

        $target = self::pathFor($path);
        Storage::disk($disk)->put($target, $jpeg);

        return $target;
    }
}
