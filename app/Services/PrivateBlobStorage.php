<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
 * so nothing changes off Vercel. When the Blob store is OIDC-only (no
 * read-write token) small server-side uploads go through the signed
 * api/blob-put.js Node handler, which holds the Vercel OIDC credentials.
 * Any remaining failure surfaces as an Arabic validation error instead of
 * an uncaught 500, and never silently writes to a disk that disappears.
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
                throw ValidationException::withMessages([
                    'file' => 'تخزين الملفات غير مهيأ على الخادم حاليًا. تواصل مع الإدارة.',
                ]);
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
    /** Serverless request bodies are capped (~4.5MB) on the Node handler too. */
    private const MAX_NODE_PUT_BYTES = 4 * 1024 * 1024;

    public function putBytes(string $bytes, string $pathname, string $contentType): string
    {
        $token = $this->token();

        if ($token === '') {
            return $this->putBytesViaNodeHandler($bytes, $pathname, $contentType);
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
            throw ValidationException::withMessages([
                'file' => 'تعذر رفع الملف إلى التخزين الدائم. حاول مرة أخرى.',
            ]);
        }

        $url = $response->json('url');

        if (! $response->successful() || ! is_string($url) || $url === '') {
            throw ValidationException::withMessages([
                'file' => 'تعذر رفع الملف إلى التخزين الدائم. حاول مرة أخرى.',
            ]);
        }

        return $url;
    }

    /**
     * OIDC-only store: hand the bytes to api/blob-put.js with a short-lived
     * APP_KEY-signed token; the Node function uploads with Vercel OIDC.
     */
    private function putBytesViaNodeHandler(string $bytes, string $pathname, string $contentType): string
    {
        $failure = static fn (): ValidationException => ValidationException::withMessages([
            'file' => 'تعذر رفع الملف إلى التخزين الدائم. حاول مرة أخرى أو تواصل مع الإدارة.',
        ]);

        if (! $this->blobEnabled() || strlen($bytes) > self::MAX_NODE_PUT_BYTES) {
            throw $failure();
        }

        $handle = (string) config('services.vercel_blob.put_handle_url', '/api/blob-put');
        $url = str_starts_with($handle, 'http')
            ? $handle
            : rtrim((string) config('app.url', ''), '/').'/'.ltrim($handle, '/');
        $key = config('app.key');

        if (! str_starts_with($url, 'http') || ! is_string($key) || trim($key) === '') {
            throw $failure();
        }

        $encodedPayload = rtrim(strtr(base64_encode(json_encode([
            'pathname' => $pathname,
            'content_type' => $contentType,
            'expires_at_ms' => now()->getTimestampMs() + 300_000,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $signedToken = $encodedPayload.'.'.hash_hmac('sha256', $encodedPayload, $key);

        try {
            $response = Http::timeout(30)
                ->connectTimeout(5)
                ->withHeaders(['X-Blob-Put-Token' => $signedToken])
                ->withBody($bytes, $contentType)
                ->post($url);
        } catch (Throwable) {
            throw $failure();
        }

        $blobUrl = $response->json('url');

        if (! $response->successful() || ! is_string($blobUrl) || $blobUrl === '') {
            throw $failure();
        }

        return $blobUrl;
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
