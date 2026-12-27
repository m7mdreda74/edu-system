<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Issues upload authorizations and validates completed private Vercel Blob uploads.
 *
 * The authorization format is intentionally language-neutral:
 *
 *     base64url(JSON payload).hex(HMAC-SHA256(base64url payload, APP_KEY))
 *
 * This lets the JavaScript upload function verify the authorization without
 * exposing any Vercel Blob credentials to the browser.
 */
final class CurriculumBlobUpload
{
    public const KIND_BOOKLET = 'booklet';

    public const KIND_HOMEWORK = 'homework';

    public const KIND_EXAM = 'exam';

    public const KIND_VIDEO = 'video';

    public const KIND_RESOURCE = 'resource';

    public const KIND_RECEIPT = 'receipt';

    public const KIND_TEACHER_ASSESSMENT = 'teacher-assessment';

    public const KIND_STUDENT_SUBMISSION = 'student-submission';

    public const MAX_BYTES = 25 * 1024 * 1024;

    public const MAX_VIDEO_BYTES = 512 * 1024 * 1024;

    public const MAX_RECEIPT_BYTES = 8 * 1024 * 1024;

    /** Teacher assessment files and student paper submissions (UI promise). */
    public const MAX_ASSESSMENT_BYTES = 10 * 1024 * 1024;

    /**
     * Extension => MIME map per assessment kind. Mirrors the multipart
     * validation rules so direct uploads accept exactly the same files.
     *
     * @var array<string, array<string, string>>
     */
    public const ASSESSMENT_TYPES = [
        self::KIND_TEACHER_ASSESSMENT => [
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'zip' => 'application/zip',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
        ],
        self::KIND_STUDENT_SUBMISSION => [
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
        ],
    ];

    public const AUTHORIZATION_TTL_SECONDS = 300;

    public const DOWNLOAD_TTL_SECONDS = 900;

    private const ALLOWED_BLOB_HOST_SUFFIXES = [
        '.private.blob.vercel-storage.com',
        '.public.blob.vercel-storage.com',
        '.blob.vercel-storage.com',
    ];

    /** @var list<string> */
    private const ALLOWED_EXTENSIONS = [
        'doc',
        'docx',
        'jpeg',
        'jpg',
        'odt',
        'pdf',
        'png',
        'ppt',
        'pptx',
        'zip',
        'm4v',
        'mov',
        'mp4',
        'webm',
        'ogv',
        'gif',
    ];

    /** @var list<string> */
    private const ALLOWED_CONTENT_TYPES = [
        'application/msword',
        'application/pdf',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/zip',
        'application/vnd.ms-powerpoint',
        'image/jpeg',
        'image/png',
        'video/mp4',
        'video/quicktime',
        'video/webm',
        'video/x-m4v',
    ];

    /** @var list<string> */
    private const KINDS = [
        self::KIND_BOOKLET,
        self::KIND_HOMEWORK,
        self::KIND_EXAM,
        self::KIND_VIDEO,
        self::KIND_RESOURCE,
    ];

    public function enabled(): bool
    {
        return filter_var(
            config('services.vercel_blob.enabled', false),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    public function expectedPrefix(int $teacherId, string $kind, int $targetId): string
    {
        $this->assertPositiveId($teacherId, 'teacher');
        $this->assertKind($kind);
        $this->assertPositiveId($targetId, 'target');

        return "curriculum/{$teacherId}/{$kind}/{$targetId}/";
    }

    public function maxBytesFor(string $kind): int
    {
        $this->assertKind($kind);

        return $kind === self::KIND_VIDEO ? self::MAX_VIDEO_BYTES : self::MAX_BYTES;
    }

    /**
     * @return array{
     *     authorization: string,
     *     pathname: string,
     *     teacher_id: int,
     *     kind: string,
     *     target_id: int,
     *     max_bytes: int,
     *     expires_at_ms: int
     * }
     */
    public function issueAuthorization(
        int $teacherId,
        string $kind,
        int $targetId,
        string $pathname,
    ): array {
        $this->assertEnabled();
        $this->assertExpectedPathname($pathname, $teacherId, $kind, $targetId);

        $payload = [
            'pathname' => $pathname,
            'teacher_id' => $teacherId,
            'kind' => $kind,
            'target_id' => $targetId,
            'max_bytes' => $this->maxBytesFor($kind),
            'allowed_content_types' => $this->allowedContentTypesFor($kind),
            'expires_at_ms' => now()->getTimestampMs() + (self::AUTHORIZATION_TTL_SECONDS * 1000),
        ];

        $encodedPayload = $this->base64UrlEncode(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $signature = hash_hmac('sha256', $encodedPayload, $this->signingKey());

        return [
            'authorization' => "{$encodedPayload}.{$signature}",
            ...$payload,
        ];
    }

    /**
     * Validate the immutable Blob URL returned after a successful client upload.
     *
     * The returned string is safe to persist as the curriculum attachment URL.
     */
    public function validateCompleted(
        string $url,
        string $pathname,
        int $teacherId,
        string $kind,
        int $targetId,
    ): string {
        $this->assertEnabled();
        $this->assertExpectedPathname($pathname, $teacherId, $kind, $targetId);

        $parts = parse_url($url);

        if (
            ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! isset($parts['host'], $parts['path'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
        ) {
            throw new InvalidArgumentException('The completed Blob URL is invalid.');
        }

        $host = strtolower($parts['host']);
        $this->assertPublicBlobHost($host);

        if (! str_starts_with($parts['path'], '/') || str_starts_with($parts['path'], '//')) {
            throw new InvalidArgumentException('The completed Blob URL has an invalid path.');
        }

        $urlPathname = rawurldecode(substr($parts['path'], 1));

        if ($urlPathname !== $pathname) {
            $expectedStem = (string) pathinfo($pathname, PATHINFO_FILENAME);
            $expectedExt = strtolower((string) pathinfo($pathname, PATHINFO_EXTENSION));
            $urlStem = (string) pathinfo($urlPathname, PATHINFO_FILENAME);
            $urlExt = strtolower((string) pathinfo($urlPathname, PATHINFO_EXTENSION));

            if ($expectedExt !== $urlExt || ! str_starts_with($urlStem, $expectedStem)) {
                throw new InvalidArgumentException('The completed Blob URL does not match its pathname.');
            }
        }

        // H5: the object must actually exist with an allowed type/size.
        $this->verifyObjectExists($url, $this->maxBytesFor($kind), $this->allowedContentTypesFor($kind));

        return $url;
    }

    /**
     * H5: fetch a completed receipt server-side and return the SHA-256 of
     * the real bytes. The client-supplied hash is never trusted.
     */
    public function verifyCompletedReceipt(string $url, string $pathname, int $studentId, int $subscriptionId): string
    {
        $this->validateCompletedReceipt($url, $pathname, $studentId, $subscriptionId);

        $extension = strtolower((string) pathinfo($pathname, PATHINFO_EXTENSION));
        $expectedMime = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'webp' => 'image/webp', 'pdf' => 'application/pdf',
        ][$extension];

        if (trim((string) config('services.vercel_blob.token', '')) === '') {
            $verified = $this->nodeBlobVerify($pathname, $url, true);
            $size = (int) ($verified['size'] ?? 0);
            $contentType = strtolower(trim(explode(';', (string) ($verified['content_type'] ?? ''))[0]));
            $hash = (string) ($verified['sha256'] ?? '');

            if ($verified !== null) {
                if ($size < 1
                    || $size > self::MAX_RECEIPT_BYTES
                    || ($contentType !== '' && $contentType !== $expectedMime)
                    || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                    throw new InvalidArgumentException('The uploaded receipt could not be verified.');
                }

                return $hash;
            }
            // Node handler unreachable: fall through to the direct fetch.
        }

        try {
            $response = $this->blobHttp()->get($url);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not fetch the uploaded receipt for verification.', previous: $e);
        }

        $body = $response->body();
        $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));

        if (! $response->successful()
            || $body === ''
            || strlen($body) > self::MAX_RECEIPT_BYTES
            || ($contentType !== '' && $contentType !== $expectedMime)) {
            throw new InvalidArgumentException('The uploaded receipt could not be verified.');
        }

        // Sniff the real bytes too; a renamed non-image must not pass.
        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        if ($sniffed !== $expectedMime) {
            throw new InvalidArgumentException('The uploaded receipt type does not match its contents.');
        }

        return hash('sha256', $body);
    }

    /** @param list<string> $allowedContentTypes */
    private function verifyObjectExists(string $url, int $maxBytes, array $allowedContentTypes): void
    {
        // Unit tests use synthetic URLs; real verification runs in deployed
        // environments (or when explicitly enabled).
        if (app()->environment('testing')
            && ! filter_var(config('services.vercel_blob.verify_objects', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $verified = null;
        if (trim((string) config('services.vercel_blob.token', '')) === '') {
            $pathname = rawurldecode(ltrim((string) parse_url($url, PHP_URL_PATH), '/'));
            $verified = $this->nodeBlobVerify($pathname, $url, false);
        }

        if ($verified !== null) {
            $size = (int) ($verified['size'] ?? 0);
            $contentType = strtolower(trim(explode(';', (string) ($verified['content_type'] ?? ''))[0]));
        } else {
            try {
                $response = $this->blobHttp()->head($url);
            } catch (Throwable $e) {
                throw new RuntimeException('Could not verify the uploaded Blob object.', previous: $e);
            }

            if (! $response->successful()) {
                throw new InvalidArgumentException('The uploaded Blob object could not be verified.');
            }

            $size = (int) $response->header('Content-Length');
            $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        }

        if (($size > 0 && $size > $maxBytes)
            || ($contentType !== '' && ! in_array($contentType, $allowedContentTypes, true))) {
            throw new InvalidArgumentException('The uploaded Blob object could not be verified.');
        }
    }

    /**
     * Ask api/blob-verify.js (OIDC credentials) to head/hash a private Blob
     * object. Used only when no BLOB_READ_WRITE_TOKEN is configured.
     *
     * @return array{size: int, content_type: string, sha256?: string}|null
     */
    private function nodeBlobVerify(string $pathname, ?string $blobUrl, bool $withHash): ?array
    {
        $handle = (string) config('services.vercel_blob.verify_handle_url', '/api/blob-verify');
        $url = str_starts_with($handle, 'http')
            ? $handle
            : rtrim((string) config('app.url', ''), '/').'/'.ltrim($handle, '/');

        if (! str_starts_with($url, 'http')) {
            return null;
        }

        $token = $this->signPayload([
            'pathname' => $pathname,
            'blob_url' => $blobUrl,
            'hash' => $withHash,
            'expires_at_ms' => now()->getTimestampMs() + (self::AUTHORIZATION_TTL_SECONDS * 1000),
        ]);

        try {
            $response = Http::timeout(25)->connectTimeout(5)
                ->acceptJson()
                ->post($url, ['token' => $token]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful() || ! is_array($response->json())) {
            return null;
        }

        return $response->json();
    }

    /** @param array<string, mixed> $payload */
    private function signPayload(array $payload): string
    {
        $encodedPayload = $this->base64UrlEncode(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $signature = hash_hmac('sha256', $encodedPayload, $this->signingKey());

        return "{$encodedPayload}.{$signature}";
    }

    private function blobHttp(): \Illuminate\Http\Client\PendingRequest
    {
        $http = Http::timeout(15)->connectTimeout(5);
        $token = trim((string) config('services.vercel_blob.token', ''));
        if ($token !== '') {
            $http = $http->withToken($token);
        }
        return $http;
    }

    /**
     * Issue a direct-upload authorization for a private payment receipt.
     * Receipts must bypass the serverless filesystem because it is not durable.
     *
     * @return array{authorization: string, pathname: string, max_bytes: int, expires_at_ms: int}
     */
    public function issueReceiptAuthorization(
        int $studentId,
        int $subscriptionId,
        string $extension,
        string $contentType,
        int $fileSize,
    ): array {
        $this->assertEnabled();
        $this->assertPositiveId($studentId, 'student');
        $this->assertPositiveId($subscriptionId, 'subscription');

        $extension = strtolower(trim($extension));
        $receiptTypes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
        ];

        if (! isset($receiptTypes[$extension]) || $receiptTypes[$extension] !== $contentType) {
            throw new InvalidArgumentException('The payment receipt type is not allowed.');
        }

        if ($fileSize < 1 || $fileSize > self::MAX_RECEIPT_BYTES) {
            throw new InvalidArgumentException('The payment receipt is too large.');
        }

        $pathname = "payments/receipts/{$studentId}/{$subscriptionId}/".Str::uuid().".{$extension}";
        $expiresAtMs = now()->getTimestampMs() + (self::AUTHORIZATION_TTL_SECONDS * 1000);
        $payload = [
            'pathname' => $pathname,
            'kind' => self::KIND_RECEIPT,
            'student_id' => $studentId,
            'subscription_id' => $subscriptionId,
            'max_bytes' => self::MAX_RECEIPT_BYTES,
            'allowed_content_types' => [$contentType],
            'expires_at_ms' => $expiresAtMs,
        ];

        $encodedPayload = $this->base64UrlEncode(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $signature = hash_hmac('sha256', $encodedPayload, $this->signingKey());

        return [
            'authorization' => "{$encodedPayload}.{$signature}",
            'pathname' => $pathname,
            'max_bytes' => self::MAX_RECEIPT_BYTES,
            'expires_at_ms' => $expiresAtMs,
        ];
    }

    /** Validate the private Blob URL returned after a receipt upload. */
    public function validateCompletedReceipt(
        string $url,
        string $pathname,
        int $studentId,
        int $subscriptionId,
    ): string {
        $this->assertEnabled();
        $this->assertPositiveId($studentId, 'student');
        $this->assertPositiveId($subscriptionId, 'subscription');

        $prefix = "payments/receipts/{$studentId}/{$subscriptionId}/";
        if (! str_starts_with($pathname, $prefix)) {
            throw new InvalidArgumentException('The payment receipt path is outside the expected subscription.');
        }

        $extension = strtolower((string) pathinfo($pathname, PATHINFO_EXTENSION));
        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            throw new InvalidArgumentException('The payment receipt file type is not allowed.');
        }

        $this->assertSafePathname($pathname);
        $this->assertBlobUrlMatchesPathname($url, $pathname);

        return $url;
    }

    /**
     * Issue a direct-upload authorization for a teacher assessment file or a
     * student paper submission. These bypass the 4.5MB serverless request
     * body cap while keeping the promised 10MB limit. Callers must check
     * ownership/subscription before issuing.
     *
     * @return array{authorization: string, pathname: string, max_bytes: int, expires_at_ms: int}
     */
    public function issueAssessmentAuthorization(
        int $userId,
        string $kind,
        ?int $targetId,
        string $extension,
        string $contentType,
        int $fileSize,
    ): array {
        $this->assertEnabled();
        $this->assertPositiveId($userId, 'user');
        $types = $this->assessmentTypes($kind);

        if ($kind === self::KIND_STUDENT_SUBMISSION) {
            $this->assertPositiveId((int) $targetId, 'target');
        }

        $extension = strtolower(trim($extension));

        if (! isset($types[$extension]) || $types[$extension] !== $contentType) {
            throw new InvalidArgumentException('The assessment file type is not allowed.');
        }

        if ($fileSize < 1 || $fileSize > self::MAX_ASSESSMENT_BYTES) {
            throw new InvalidArgumentException('The assessment file is too large.');
        }

        $pathname = $this->assessmentPrefix($userId, $kind, $targetId).Str::uuid().".{$extension}";
        $expiresAtMs = now()->getTimestampMs() + (self::AUTHORIZATION_TTL_SECONDS * 1000);
        $payload = [
            'pathname' => $pathname,
            'kind' => $kind,
            'user_id' => $userId,
            'target_id' => $targetId,
            'max_bytes' => self::MAX_ASSESSMENT_BYTES,
            'allowed_content_types' => [$contentType],
            'expires_at_ms' => $expiresAtMs,
        ];

        return [
            'authorization' => $this->signPayload($payload),
            'pathname' => $pathname,
            'max_bytes' => self::MAX_ASSESSMENT_BYTES,
            'expires_at_ms' => $expiresAtMs,
        ];
    }

    /** Validate the private Blob URL returned after an assessment upload. */
    public function validateCompletedAssessment(
        string $url,
        string $pathname,
        int $userId,
        string $kind,
        ?int $targetId,
    ): string {
        $this->assertEnabled();
        $this->assertPositiveId($userId, 'user');
        $types = $this->assessmentTypes($kind);

        if ($kind === self::KIND_STUDENT_SUBMISSION) {
            $this->assertPositiveId((int) $targetId, 'target');
        }

        if (! str_starts_with($pathname, $this->assessmentPrefix($userId, $kind, $targetId))) {
            throw new InvalidArgumentException('The assessment path is outside the expected prefix.');
        }

        $extension = strtolower((string) pathinfo($pathname, PATHINFO_EXTENSION));
        if (! isset($types[$extension])) {
            throw new InvalidArgumentException('The assessment file type is not allowed.');
        }

        $this->assertSafePathname($pathname);
        $this->assertBlobUrlMatchesPathname($url, $pathname);
        $this->verifyObjectExists($url, self::MAX_ASSESSMENT_BYTES, array_values(array_unique($types)));

        return $url;
    }

    private function assessmentPrefix(int $userId, string $kind, ?int $targetId): string
    {
        return $kind === self::KIND_TEACHER_ASSESSMENT
            ? "worksheets/{$userId}/"
            : "submissions/{$userId}/{$targetId}/";
    }

    /** @return array<string, string> */
    private function assessmentTypes(string $kind): array
    {
        if (! isset(self::ASSESSMENT_TYPES[$kind])) {
            throw new InvalidArgumentException('The assessment upload kind is invalid.');
        }

        return self::ASSESSMENT_TYPES[$kind];
    }

    /**
     * Turn a stored private Blob URL into a short-lived application URL. The
     * Blob itself is never exposed to the browser, and the Node handler only
     * accepts a token signed with the server APP_KEY.
     */
    public function downloadUrlFor(string $url, int $userId): string
    {
        $parts = parse_url($url);

        if (
            ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! isset($parts['host'], $parts['path'])
        ) {
            throw new InvalidArgumentException('The stored Blob URL is invalid.');
        }

        $this->assertPublicBlobHost(strtolower($parts['host']));
        $pathname = rawurldecode(ltrim((string) $parts['path'], '/'));

        $allowedPrefixes = [
            'curriculum/',
            'payments/receipts/',
            'payout-receipts/',
            'chat_attachments/',
            'submissions/',
            'quiz_essays/',
            'materials/',
            'worksheets/',
            'resources/',
            'images/',
        ];

        $isAllowed = false;
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($pathname, $prefix)) {
                $isAllowed = true;
                break;
            }
        }

        if (! $isAllowed) {
            throw new InvalidArgumentException('The stored Blob path is outside private storage.');
        }
        $this->assertSafePathname($pathname);

        $payload = [
            'pathname' => $pathname,
            'blob_url' => $url,
            'user_id' => $userId,
            'expires_at_ms' => now()->getTimestampMs() + (self::DOWNLOAD_TTL_SECONDS * 1000),
        ];
        $encodedPayload = $this->base64UrlEncode(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $signature = hash_hmac('sha256', $encodedPayload, $this->signingKey());
        $token = "{$encodedPayload}.{$signature}";
        $handle = (string) config('services.vercel_blob.download_handle_url', '/api/blob-download');

        return rtrim($handle, '?').'?'.http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986);
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Vercel Blob curriculum uploads are disabled.');
        }
    }

    private function assertExpectedPathname(
        string $pathname,
        int $teacherId,
        string $kind,
        int $targetId,
    ): void {
        $prefix = $this->expectedPrefix($teacherId, $kind, $targetId);

        if (
            ! str_starts_with($pathname, $prefix)
            || $pathname === $prefix
            || strlen($pathname) > 950
        ) {
            throw new InvalidArgumentException('The Blob pathname is outside the expected curriculum prefix.');
        }

        $this->assertSafePathname($pathname);

        $extension = strtolower((string) pathinfo($pathname, PATHINFO_EXTENSION));
        $isVideo = in_array($extension, ['m4v', 'mov', 'mp4', 'webm'], true);

        if (($kind === self::KIND_VIDEO) !== $isVideo) {
            throw new InvalidArgumentException('The Blob file type does not match the upload kind.');
        }
    }

    private function assertSafePathname(string $pathname): void
    {
        if (
            str_starts_with($pathname, '/')
            || str_ends_with($pathname, '/')
            || str_contains($pathname, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $pathname) === 1
        ) {
            throw new InvalidArgumentException('The Blob pathname is invalid.');
        }

        foreach (explode('/', $pathname) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('The Blob pathname contains an invalid segment.');
            }
        }

        $extension = strtolower((string) pathinfo($pathname, PATHINFO_EXTENSION));

        if (! in_array($extension, [...self::ALLOWED_EXTENSIONS, 'webp'], true)) {
            throw new InvalidArgumentException('The Blob file type is not allowed.');
        }
    }

    private function assertBlobUrlMatchesPathname(string $url, string $pathname): void
    {
        $parts = parse_url($url);

        if (
            ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! isset($parts['host'], $parts['path'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
        ) {
            throw new InvalidArgumentException('The completed Blob URL is invalid.');
        }

        $this->assertPublicBlobHost(strtolower($parts['host']));

        $urlPathname = rawurldecode(ltrim((string) $parts['path'], '/'));
        if ($urlPathname !== $pathname) {
            throw new InvalidArgumentException('The completed Blob URL does not match its pathname.');
        }
    }

    /** @return list<string> */
    private function allowedContentTypesFor(string $kind): array
    {
        return $kind === self::KIND_VIDEO
            ? [
                'video/mp4',
                'video/quicktime',
                'video/webm',
                'video/x-m4v',
            ]
            : [
                'application/msword',
                'application/pdf',
                'application/vnd.oasis.opendocument.text',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/zip',
                'image/jpeg',
                'image/png',
            ];
    }

    private function assertPublicBlobHost(string $host): void
    {
        $storeId = $this->configuredStoreId();

        if ($storeId === '') {
            throw new RuntimeException('A Vercel Blob store ID is required to validate completed uploads.');
        }

        $storeId = trim($storeId, " \t\n\r\0\x0B\"'");
        $storeId = preg_replace('/^store_/', '', $storeId) ?? $storeId;
        $storeId = preg_replace('/[^a-zA-Z0-9-]/', '', $storeId) ?? $storeId;

        if ($storeId === '') {
            throw new RuntimeException('The configured Vercel Blob store ID is invalid.');
        }

        $normalizedStoreId = strtolower($storeId);
        $isValidHost = false;

        foreach (self::ALLOWED_BLOB_HOST_SUFFIXES as $suffix) {
            if ($host === $normalizedStoreId.$suffix) {
                $isValidHost = true;
                break;
            }
        }

        if (! $isValidHost) {
            throw new InvalidArgumentException('The completed Blob URL belongs to another store.');
        }
    }

    private function configuredStoreId(): string
    {
        $configured = trim((string) config('services.vercel_blob.store_id', ''));
        $configured = trim($configured, " \t\n\r\0\x0B\"'");

        if ($configured !== '') {
            return $configured;
        }

        $token = trim((string) config('services.vercel_blob.token', ''));
        $token = trim($token, " \t\n\r\0\x0B\"'");

        if (str_starts_with($token, 'vercel_blob_rw_')) {
            $segments = explode('_', $token);

            if (isset($segments[3]) && $segments[3] !== '') {
                return $segments[3];
            }
        }

        if (str_starts_with($token, 'eyJ')) {
            $parts = explode('.', $token);
            if (isset($parts[1])) {
                $decoded = json_decode(base64_decode(strtr($parts[1], '-_', '+/'), true) ?: '', true);
                if (is_array($decoded) && ! empty($decoded['storeId'])) {
                    return (string) $decoded['storeId'];
                }
            }
        }

        return '';
    }

    private function assertKind(string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('The curriculum upload kind is invalid.');
        }
    }

    private function assertPositiveId(int $id, string $name): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException("The {$name} ID must be positive.");
        }
    }

    private function signingKey(): string
    {
        $key = config('app.key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('APP_KEY is required to authorize curriculum uploads.');
        }

        // Sign with the literal APP_KEY so a Node verifier can use process.env.APP_KEY.
        return $key;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
