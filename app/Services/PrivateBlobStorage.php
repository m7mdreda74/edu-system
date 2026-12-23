<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Durable private storage for server-side uploads.
 *
 * On Vercel the local filesystem is ephemeral, so every private upload
 * (payout receipts, chat attachments, student submissions, worksheets,
 * materials, resources, images) must land in Vercel Blob instead of the
 * local disk. The stored value is the private Blob URL, which the existing
 * authorized download routes turn into a short-lived signed URL through
 * {@see CurriculumBlobUpload::downloadUrlFor()}.
 *
 * Outside serverless (local development and tests) uploads keep using the
 * local disk with the exact stored-value formats the callers already use,
 * so nothing changes off Vercel. On serverless with Blob enabled but no
 * read-write token the upload fails closed instead of silently writing to
 * a disk that disappears, matching the curriculum/receipt behaviour.
 */
final class PrivateBlobStorage
{
    private const API_BASE = 'https://blob.vercel-storage.com';

    public function blobEnabled(): bool
    {
        return filter_var(config('services.vercel_blob.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function serverless(): bool
    {
        return filter_var(config('services.vercel_blob.serverless', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function token(): string
    {
        return trim((string) config('services.vercel_blob.token', ''));
    }

    /**
     * Store an uploaded file and return the value to persist: the private
     * Blob URL on Vercel, or the local relative path elsewhere.
     */
    public function store(UploadedFile $file, string $directory): string
    {
        if (! $this->blobEnabled()) {
            if ($this->serverless()) {
                throw new RuntimeException('Durable Blob storage is not configured on serverless.');
            }

            $stored = $file->store($directory, 'local');

            if (! is_string($stored) || $stored === '') {
                throw new RuntimeException('Could not store the uploaded file.');
            }

            return $stored;
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
        $pathname = trim($directory, '/').'/'.Str::uuid().'.'.$extension;

        return $this->putBytes(
            (string) file_get_contents($file->getRealPath()),
            $pathname,
            (string) ($file->getMimeType() ?: 'application/octet-stream'),
        );
    }

    /**
     * Same as store(), but the local fallback keeps the legacy private://
     * prefix the download routes already understand.
     */
    public function storePrivate(UploadedFile $file, string $directory): string
    {
        $stored = $this->store($file, $directory);

        return str_starts_with($stored, 'https://') ? $stored : 'private://'.$stored;
    }

    /**
     * Upload raw bytes to private Blob and return the Blob URL.
     * Used for generated files such as converted WebP images.
     */
    public function putBytes(string $bytes, string $pathname, string $contentType): string
    {
        $token = $this->token();

        if ($token === '') {
            throw new RuntimeException('BLOB_READ_WRITE_TOKEN is required for durable uploads on serverless.');
        }

        try {
            $response = Http::timeout(30)
                ->connectTimeout(5)
                ->withToken($token)
                ->withHeaders([
                    'access' => 'private',
                    'x-api-version' => '10',
                    'x-content-type' => $contentType,
                    'x-add-random-suffix' => '0',
                ])
                ->withBody($bytes, $contentType)
                ->put(self::API_BASE.'/?pathname='.rawurlencode($pathname));
        } catch (Throwable $e) {
            throw new RuntimeException('Could not upload the file to durable storage.', previous: $e);
        }

        $url = $response->json('url');

        if (! $response->successful() || ! is_string($url) || $url === '') {
            throw new RuntimeException('Durable storage rejected the upload (HTTP '.$response->status().').');
        }

        return $url;
    }

    /**
     * Fetch private Blob bytes server-side (for public images served
     * through the application). Returns [bytes, content-type] or null.
     *
     * @return array{0: string, 1: string}|null
     */
    public function fetchByPathname(string $pathname): ?array
    {
        $token = $this->token();

        if (! $this->blobEnabled() || $token === '') {
            return null;
        }

        $storeId = trim((string) config('services.vercel_blob.store_id', ''));
        $storeId = preg_replace('/^store_/', '', trim($storeId, " \t\n\r\0\x0B\"'")) ?? '';

        if ($storeId === '' && str_starts_with($token, 'vercel_blob_rw_')) {
            $segments = explode('_', $token);
            $storeId = (string) ($segments[3] ?? '');
        }

        if ($storeId === '') {
            return null;
        }

        $url = 'https://'.strtolower($storeId).'.private.blob.vercel-storage.com/'
            .implode('/', array_map('rawurlencode', explode('/', $pathname)));

        try {
            $response = Http::timeout(15)->connectTimeout(5)->withToken($token)->get($url);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful() || $response->body() === '') {
            return null;
        }

        return [
            $response->body(),
            strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0])) ?: 'application/octet-stream',
        ];
    }

    /** Private Blob URL for a pathname, or null when the store is unknown. */
    public function blobUrlForPathname(string $pathname): ?string
    {
        $storeId = trim((string) config('services.vercel_blob.store_id', ''));
        $storeId = preg_replace('/^store_/', '', trim($storeId, " \t\n\r\0\x0B\"'")) ?? '';

        if ($storeId === '' && str_starts_with($this->token(), 'vercel_blob_rw_')) {
            $segments = explode('_', $this->token());
            $storeId = (string) ($segments[3] ?? '');
        }

        if ($storeId === '') {
            return null;
        }

        return 'https://'.strtolower($storeId).'.private.blob.vercel-storage.com/'
            .implode('/', array_map('rawurlencode', explode('/', $pathname)));
    }

    /** Delete a stored value in any of the formats this app persists. */
    public function delete(?string $stored): void
    {
        if (! is_string($stored) || $stored === '') {
            return;
        }

        if (str_starts_with($stored, 'https://')) {
            $token = $this->token();

            if ($token !== '') {
                try {
                    Http::timeout(15)->connectTimeout(5)->withToken($token)
                        ->withHeaders(['x-api-version' => '10'])
                        ->delete(self::API_BASE.'/?url='.rawurlencode($stored));
                } catch (Throwable) {
                    // Best effort: an orphaned private blob is harmless.
                }
            }

            return;
        }

        if (str_starts_with($stored, 'private://')) {
            Storage::disk('local')->delete(substr($stored, strlen('private://')));

            return;
        }

        if (str_starts_with($stored, '/storage/')) {
            Storage::disk('public')->delete(substr($stored, strlen('/storage/')));

            return;
        }

        Storage::disk('local')->delete($stored);
    }
}
