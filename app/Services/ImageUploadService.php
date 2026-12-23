<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\File;

class ImageUploadService
{
    /**
     * Convert an uploaded image to WebP and save it.
     *
     * @param UploadedFile $file
     * @param string $directory
     * @param int $quality
     * @return string Publicly accessible path (starts with /storage/)
     * @throws \Exception
     */
    public static function uploadAndConvertToWebp(UploadedFile $file, string $directory, int $quality = 85): string
    {
        $imagePath = $file->getRealPath();
        $info = @getimagesize($imagePath);
        if (!$info) {
            throw new \Exception('Invalid image file');
        }

        // M4: reject decompression bombs before decoding.
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 25_000_000) {
            throw new \Exception('Image dimensions are too large.');
        }

        $mime = $info['mime'];
        $image = match ($mime) {
            'image/png' => @imagecreatefrompng($imagePath),
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($imagePath),
            'image/gif' => @imagecreatefromgif($imagePath),
            'image/webp' => @imagecreatefromwebp($imagePath),
            default => null,
        };

        if (!$image) {
            throw new \Exception('Failed to read image. Make sure the file format is valid.');
        }

        // Keep transparency for PNG/WebP
        imagealphablending($image, false);
        imagesavealpha($image, true);

        // Generate unique filename
        $filename = \Illuminate\Support\Str::random(40) . '.webp';

        // Save locally to a temporary file in WebP format
        $tempPath = tempnam(sys_get_temp_dir(), 'webp');
        if (!@imagewebp($image, $tempPath, $quality)) {
            imagedestroy($image);
            @unlink($tempPath);
            throw new \Exception('Failed to convert image to WebP.');
        }

        imagedestroy($image);

        // On Vercel the public disk is ephemeral: store the WebP bytes in
        // durable private Blob under images/... and keep the same
        // /storage/... value, which MediaController streams back.
        $blob = app(PrivateBlobStorage::class);

        if ($blob->blobEnabled()) {
            try {
                $blob->putBytes(
                    (string) file_get_contents($tempPath),
                    'images/'.trim($directory, '/').'/'.$filename,
                    'image/webp',
                );
            } finally {
                @unlink($tempPath);
            }

            return '/storage/' . trim($directory, '/') . '/' . $filename;
        }

        if (filter_var(config('services.vercel_blob.serverless', false), FILTER_VALIDATE_BOOLEAN)) {
            @unlink($tempPath);

            throw new \Exception('Durable Blob storage is not configured on serverless.');
        }

        $storedPath = Storage::disk('public')->putFileAs($directory, new File($tempPath), $filename);
        @unlink($tempPath);

        if (!$storedPath) {
            throw new \Exception('Failed to store file in public disk.');
        }

        return '/storage/' . $storedPath;
    }
}
