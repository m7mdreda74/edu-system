<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

// Asserted against the config source so a developer's local .env
// overrides cannot make these fail (or silently pass).
it('defaults to encrypted sessions and the manual payment gateway', function (): void {
    expect(file_get_contents(config_path('session.php')))
        ->toContain("env('SESSION_ENCRYPT', true)")
        ->toContain("env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production')")
        ->and(file_get_contents(config_path('services.php')))
        ->toContain("env('PAYMENT_GATEWAY', 'manual')");
});

it('keeps the public Jitsi fallback out of production config defaults', function (): void {
    $services = file_get_contents(config_path('services.php'));
    expect($services)->toContain("env('APP_ENV') === 'production' ? '' : 'meet.jit.si'")
        ->and($services)->toContain("env('JITSI_REQUIRE_AUTH', env('APP_ENV') === 'production')");
});

it('pins fail-safe production values in vercel.json', function (): void {
    $vercel = json_decode((string) file_get_contents(base_path('vercel.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($vercel['installCommand'])->toBe('npm ci')
        ->and($vercel['env'])->not->toHaveKey('JITSI_DOMAIN')
        ->and($vercel['env']['JITSI_REQUIRE_AUTH'])->toBe('true')
        ->and($vercel['env']['CACHE_STORE'])->toBe('redis')
        ->and($vercel['env']['SESSION_DRIVER'])->toBe('redis')
        // Per-instance local cache for settings/permissions so actions skip
        // the cross-region Redis round trip; short TTL bounds staleness.
        ->and($vercel['env']['CACHE_LOCAL_PATH'])->toBe('/tmp/cache-local')
        ->and($vercel['env']['PERMISSION_CACHE_STORE'])->toBe('local')
        ->and($vercel['env']['PERMISSION_CACHE_MINUTES'])->toBe('5')
        ->and($vercel['env']['SESSION_ENCRYPT'])->toBe('true')
        ->and($vercel['env']['QUEUE_CONNECTION'])->toBe('sync')
        ->and($vercel['env']['LOG_CHANNEL'])->toBe('stderr');

    // Vercel Hobby cannot run */15 crons; scheduling lives in GitHub Actions.
    $cronWorkflow = (string) file_get_contents(base_path('.github/workflows/cron.yml'));
    expect($cronWorkflow)->toContain('live-session-reminders')->toContain('*/15 * * * *');
});
