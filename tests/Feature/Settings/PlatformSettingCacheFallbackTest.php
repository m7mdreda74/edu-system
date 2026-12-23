<?php

declare(strict_types=1);

use App\Domain\Settings\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// Regression: on Vercel the local file-cache path was baked at build time
// (/vercel/build/...) and did not exist at runtime, so getAllCached()
// threw on every Inertia page and the whole site 500'd. A broken cache
// layer must degrade to the shared cache / direct query instead.
it('falls back when the local cache store is broken', function () {
    // Migrations already seed platform_name, so update-or-create.
    PlatformSetting::updateOrCreate(
        ['key' => 'platform_name'],
        ['value' => 'بوابة المجد', 'type' => 'string'],
    );

    // Point the local store under a regular file so writes always fail.
    $blocker = tempnam(sys_get_temp_dir(), 'cache-blocker');
    config([
        'cache.stores.local.path' => $blocker . '/local',
        'cache.stores.local.lock_path' => $blocker . '/local',
    ]);
    Cache::forgetDriver('local');
    PlatformSetting::clearRuntimeCache();

    expect(PlatformSetting::getAllCached())
        ->toMatchArray(['platform_name' => 'بوابة المجد']);

    @unlink($blocker);
});
