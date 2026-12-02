<?php

namespace App\Helpers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FileUploadHelper
{
    /**
     * Upload a file from base64 data URI or UploadedFile instance.
     *
     * @param  string|UploadedFile|null  $file
     * @param  string  $folder  Storage disk name (or path prefix when using public disk)
     * @return string Stored relative path / filename
     */
    public function uploadFile($file, $folder)
    {
        if (!$file) {
            return '';
        }

        $diskExists = array_key_exists($folder, config('filesystems.disks', []));

        // Multipart / Filament / API UploadedFile
        if ($file instanceof UploadedFile) {
            if (! $file->isValid() || $file->getSize() > 100 * 1024 * 1024) {
                throw ValidationException::withMessages(['file' => 'Invalid file or file exceeds 100 MB.']);
            }
            $this->safeExtension($file->getMimeType());
            $file = $this->compressUploadedImage($file);
            $extension = $this->safeExtension($file->getMimeType());
            $fileName = Str::random(10) . '.' . $extension;

            if ($diskExists) {
                Storage::disk($folder)->putFileAs('', $file, $fileName);
                return $fileName;
            }

            $path = trim($folder, '/') . '/' . $fileName;
            Storage::disk('public')->putFileAs(trim($folder, '/'), $file, $fileName);
            return $path;
        }

        // Legacy base64 data URI support
        if (!is_string($file) || !str_contains($file, ';base64,')) {
            return '';
        }

        if (strlen($file) > 28 * 1024 * 1024 || ! preg_match('/^data:[a-z0-9.+-]+\/[a-z0-9.+-]+;base64,([a-z0-9+\/\r\n= ]+)$/i', $file, $matches)) {
            throw ValidationException::withMessages(['file' => 'Invalid encoded upload or file exceeds 20 MB.']);
        }
        $contents = base64_decode(str_replace(' ', '+', $matches[1]), true);
        if ($contents === false || strlen($contents) > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Invalid encoded upload or file exceeds 20 MB.']);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $extension = $this->safeExtension($mime);
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesizefromstring($contents);
            if (! $size || $size[0] * $size[1] > 25000000) {
                throw ValidationException::withMessages(['file' => 'Invalid image or image dimensions exceed the supported limit.']);
            }
        }
        $fileName = Str::random(32) . '.' . $extension;

        if ($diskExists) {
            Storage::disk($folder)->put($fileName, $contents);
            return $fileName;
        }

        $path = trim($folder, '/') . '/' . $fileName;
        Storage::disk('public')->put($path, $contents);
        return $path;
    }

    private function safeExtension(?string $mime): string
    {
        $types = [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            'image/gif' => 'gif', 'image/avif' => 'avif',
            'application/pdf' => 'pdf', 'video/mp4' => 'mp4', 'video/webm' => 'webm',
            'video/quicktime' => 'mov', 'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg',
        ];
        if (! isset($types[$mime])) {
            throw ValidationException::withMessages(['file' => 'This file type is not permitted. Upload an image, PDF or supported media file.']);
        }
        return $types[$mime];
    }

    public function getFile($filename, $folder)
    {
        if ($filename == '') {
            return '';
        }

        return MediaUrlHelper::resolve(
            str_contains($filename, '/') ? $filename : trim($folder, '/') . '/' . $filename
        );
    }

    /**
     * Resize/compress images so listings stay in MB, not GB originals.
     */
    protected function compressUploadedImage(UploadedFile $file): UploadedFile
    {
        $mime = (string) $file->getMimeType();
        if (! str_starts_with($mime, 'image/') || $mime === 'image/svg+xml' || $mime === 'image/gif') {
            return $file;
        }

        $tmp = @file_get_contents($file->getRealPath());
        if ($tmp === false) {
            return $file;
        }
        $size = @getimagesizefromstring($tmp);
        if (! $size || $size[0] * $size[1] > 25000000) {
            throw ValidationException::withMessages(['file' => 'Image dimensions exceed the supported limit.']);
        }
        $src = @imagecreatefromstring($tmp);
        if (! $src) {
            return $file;
        }

        $width = imagesx($src);
        $height = imagesy($src);
        $max = 1600;
        if ($width > $max || $height > $max) {
            $scale = min($max / $width, $max / $height);
            $newW = max(1, (int) round($width * $scale));
            $newH = max(1, (int) round($height * $scale));
            $dst = imagecreatetruecolor($newW, $newH);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);
            imagedestroy($src);
            $src = $dst;
        }

        $outPath = sys_get_temp_dir() . '/' . Str::random(12) . '.jpg';
        imagejpeg($src, $outPath, 78);
        imagedestroy($src);

        return new UploadedFile($outPath, pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) . '.jpg', 'image/jpeg', null, true);
    }
}
