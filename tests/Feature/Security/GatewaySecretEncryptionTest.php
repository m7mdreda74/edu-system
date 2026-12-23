<?php

declare(strict_types=1);

use App\Domain\Settings\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('stores gateway secret settings encrypted at rest and reads them back decrypted', function (): void {
    PlatformSetting::updateOrCreate(
        ['key' => 'tap_secret_key'],
        ['value' => 'sk_test_example_secret', 'type' => 'string'],
    );

    $raw = DB::table('platform_settings')->where('key', 'tap_secret_key')->value('value');

    expect($raw)->not->toBe('sk_test_example_secret')
        ->and(PlatformSetting::getSecret('tap_secret_key'))->toBe('sk_test_example_secret')
        ->and(PlatformSetting::query()->where('key', 'tap_secret_key')->first()->value)
        ->toBe('sk_test_example_secret');
});

it('still reads legacy plaintext secret rows written before encryption', function (): void {
    DB::table('platform_settings')->updateOrInsert(
        ['key' => 'fatora_api_key'],
        ['value' => 'legacy-plain-key', 'type' => 'string', 'created_at' => now(), 'updated_at' => now()],
    );

    expect(PlatformSetting::getSecret('fatora_api_key'))->toBe('legacy-plain-key');
});

it('does not encrypt ordinary settings', function (): void {
    PlatformSetting::updateOrCreate(
        ['key' => 'platform_name'],
        ['value' => 'بوابة المجد', 'type' => 'string'],
    );

    $raw = DB::table('platform_settings')->where('key', 'platform_name')->value('value');

    expect($raw)->toBe('بوابة المجد');
});

it('never exposes gateway secrets in the cached client settings payload', function (): void {
    PlatformSetting::updateOrCreate(
        ['key' => 'tap_secret_key'],
        ['value' => 'sk_test_example_secret', 'type' => 'string'],
    );

    expect(PlatformSetting::getAllCached())->not->toHaveKey('tap_secret_key');
});
