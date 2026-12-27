<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\CurriculumBlobUpload;
use App\Services\PrivateBlobStorage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves public images stored under /storage/... paths.
 *
 * On Vercel the bytes live in private Blob under images/... and are
 * streamed through the application; locally the public disk file is
 * served directly. Only image extensions are ever served here.
 */
class MediaController extends Controller
{
    public function show(string $path, PrivateBlobStorage $blob): Response
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        abort_unless(
            in_array($extension, ['webp', 'jpg', 'jpeg', 'png', 'gif', 'mp4', 'webm', 'mov', 'ogv'], true)
                && ! str_contains($path, '..')
                && ! str_starts_with($path, '/'),
            404,
        );

        if (in_array($extension, ['mp4', 'webm', 'mov', 'ogv'], true)) {
            $blobUrl = $blob->blobUrlForPathname('images/'.$path);

            if ($blobUrl !== null && $blob->blobEnabled()) {
                return redirect(app(CurriculumBlobUpload::class)->downloadUrlFor($blobUrl, 0));
            }
        }

        $fetched = $blob->fetchByPathname('images/'.$path);

        if ($fetched !== null) {
            [$bytes, $contentType] = $fetched;

            return response($bytes, 200, [
                'Content-Type' => $contentType,
                'Cache-Control' => 'public, max-age=86400, immutable',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        // OIDC-only Blob store: bytes cannot be fetched server-side without
        // a token, so hand the browser a short-lived signed download URL.
        $blobUrl = $blob->blobUrlForPathname('images/'.$path);
        if ($blobUrl !== null && $blob->blobEnabled()) {
            return redirect(app(CurriculumBlobUpload::class)->downloadUrlFor($blobUrl, 0));
        }

        $disk = Storage::disk('public');
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path), [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
