<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class VehicleImageVariants
{
    public function variants(?string $url, bool $generate = false): array
    {
        $disk = Storage::disk('public');
        $base = rtrim($disk->url(''), '/').'/';
        if ($url && ! str_starts_with($url, '/') && ! preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
            $url = $disk->url($url);
        }
        if (! $url || ! str_starts_with($url, $base)) {
            return [];
        }
        $relative = rawurldecode(substr($url, strlen($base)));
        $root = realpath($disk->path(''));
        $source = realpath($disk->path($relative));
        if (! $root || ! $source || ! str_starts_with($source, $root.DIRECTORY_SEPARATOR) || ! is_file($source)) {
            return [];
        }
        $info = @getimagesize($source);
        // Bound decoder memory; GIFs and remote URLs retain their original behaviour.
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 24000000) {
            return [];
        }
        $key = hash('sha256', $relative.'|'.filemtime($source).'|'.filesize($source));
        $result = [];
        $image = null;
        foreach ([160, 480, 960] as $width) {
            $target = 'vehicle-previews/'.$key.'-'.$width.'.webp';
            if ($generate && ! $disk->exists($target) && function_exists('imagewebp')) {
                $image ??= @imagecreatefromstring(file_get_contents($source));
                if (! $image) { break; }
                $w = min($width, $info[0]);
                $h = max(1, (int) round($info[1] * $w / $info[0]));
                $preview = imagecreatetruecolor($w, $h);
                imagealphablending($preview, false);
                imagesavealpha($preview, true);
                imagecopyresampled($preview, $image, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
                ob_start();
                imagewebp($preview, null, 78);
                $bytes = ob_get_clean();
                imagedestroy($preview);
                if ($bytes) { $disk->put($target, $bytes); }
            }
            if ($disk->exists($target)) { $result[$width] = $disk->url($target); }
        }
        if ($image) { imagedestroy($image); }
        return $result;
    }
}
