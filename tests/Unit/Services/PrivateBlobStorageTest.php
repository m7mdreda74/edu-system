<?php

declare(strict_types=1);

use App\Services\CurriculumBlobUpload;
use App\Services\PrivateBlobStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config()->set([
        'app.key' => 'base64:test-signing-key',
        'services.vercel_blob.enabled' => true,
        'services.vercel_blob.serverless' => true,
        'services.vercel_blob.store_id' => 'teststore123',
        'services.vercel_blob.token' => 'vercel_blob_rw_teststore123_secret',
    ]);
});

it('uploads private files to Blob and returns the Blob URL', function () {
    Http::fake([
        'blob.vercel-storage.com/*' => Http::response([
            'url' => 'https://teststore123.private.blob.vercel-storage.com/chat_attachments/file.pdf',
        ], 200),
    ]);

    $file = UploadedFile::fake()->create('solution.pdf', 10, 'application/pdf');
    $stored = app(PrivateBlobStorage::class)->storePrivate($file, 'chat_attachments');

    expect($stored)->toBe('https://teststore123.private.blob.vercel-storage.com/chat_attachments/file.pdf');

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), 'pathname=chat_attachments%2F')
        && $request->header('access') === ['private']);
});

it('uploads through the signed Node handler when the Blob store is OIDC-only', function () {
    config()->set([
        'services.vercel_blob.token' => '',
        'app.url' => 'https://almagd-gate.vercel.app',
    ]);
    Http::fake([
        'almagd-gate.vercel.app/api/blob-put' => Http::response([
            'url' => 'https://teststore123.private.blob.vercel-storage.com/payout-receipts/receipt.png',
            'pathname' => 'payout-receipts/receipt.png',
        ], 200),
    ]);

    $file = UploadedFile::fake()->create('receipt.png', 10, 'image/png');
    $stored = app(PrivateBlobStorage::class)->store($file, 'payout-receipts');

    expect($stored)->toBe('https://teststore123.private.blob.vercel-storage.com/payout-receipts/receipt.png');
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://almagd-gate.vercel.app/api/blob-put'
        && $request->header('X-Blob-Put-Token') !== []);
});

it('fails with an Arabic validation error instead of a 500 when OIDC upload is unavailable', function () {
    config()->set([
        'services.vercel_blob.token' => '',
        'app.url' => 'https://almagd-gate.vercel.app',
    ]);
    Http::fake([
        'almagd-gate.vercel.app/api/blob-put' => Http::response(['error' => 'nope'], 400),
    ]);

    $file = UploadedFile::fake()->create('receipt.png', 10, 'image/png');

    expect(fn () => app(PrivateBlobStorage::class)->store($file, 'payout-receipts'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('keeps the legacy local formats outside serverless', function () {
    config()->set([
        'services.vercel_blob.enabled' => false,
        'services.vercel_blob.serverless' => false,
    ]);
    Storage::fake('local');

    $file = UploadedFile::fake()->create('homework.pdf', 10, 'application/pdf');
    $stored = app(PrivateBlobStorage::class)->storePrivate($file, 'submissions');

    expect($stored)->toStartWith('private://submissions/');
    Storage::disk('local')->assertExists(substr($stored, strlen('private://')));
});

it('signs download URLs for every generalized private prefix', function (string $pathname) {
    $url = 'https://teststore123.private.blob.vercel-storage.com/'.$pathname;
    $download = app(CurriculumBlobUpload::class)->downloadUrlFor($url, 7);

    expect($download)->toContain('/api/blob-download?token=');
})->with([
    'payout-receipts/receipt.png',
    'chat_attachments/file.pdf',
    'submissions/homework.pdf',
    'quiz_essays/3/q9/answer.pdf',
    'materials/sheet.docx',
    'worksheets/exam.pdf',
    'resources/5/booklet.pdf',
    'images/avatars/photo.webp',
    'images/teacher-intro-videos/intro.mp4',
]);

it('rejects download URLs outside the private prefixes', function () {
    $url = 'https://teststore123.private.blob.vercel-storage.com/secret/file.pdf';

    expect(fn () => app(CurriculumBlobUpload::class)->downloadUrlFor($url, 7))
        ->toThrow(InvalidArgumentException::class);
});
