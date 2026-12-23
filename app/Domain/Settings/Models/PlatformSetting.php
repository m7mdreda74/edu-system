<?php

declare(strict_types=1);

namespace App\Domain\Settings\Models;

use App\Support\PlatformSettingRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PlatformSetting extends Model
{
    private const HIDDEN_FROM_CLIENT_KEYS = [
        'active_gateway',
        'tap_publishable_key',
        'tap_secret_key',
        'fatora_api_key',
        'manual_payment_methods',
    ];

    protected $fillable = [
        'key',
        'value',
        'type',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $runtimeCache = null;

    /**
     * Get all settings as a key-value pair and cache them forever until updated.
     *
     * @return array<string, mixed>
     */
    public static function getAllCached(): array
    {
        if (self::$runtimeCache !== null) {
            return self::$runtimeCache;
        }

        // Short-TTL per-instance layer in front of the shared cache: shared
        // props read settings on every Inertia request, and the shared
        // Redis is cross-region, so a warm instance should not pay that
        // round trip per action. 60s bounds cross-instance staleness after
        // an admin edits settings (the editing instance clears both).
        //
        // Fail-safe: settings are read on EVERY Inertia page, so a broken
        // cache layer (e.g. a build-time-baked local cache path that does
        // not exist at runtime on Vercel) must degrade to the shared cache
        // or a direct query, never 500 the whole site.
        try {
            return self::$runtimeCache = Cache::store('local')->remember(
                'platform_settings',
                now()->addSeconds(60),
                fn () => self::rememberShared(),
            );
        } catch (\Throwable) {
            try {
                return self::$runtimeCache = self::rememberShared();
            } catch (\Throwable) {
                return self::$runtimeCache = self::querySettings();
            }
        }
    }

    /** @return array<string, mixed> */
    private static function rememberShared(): array
    {
        return Cache::remember(
            'platform_settings',
            now()->addHours(6),
            fn () => self::querySettings(),
        );
    }

    /** @return array<string, mixed> */
    private static function querySettings(): array
    {
        return self::query()
            ->whereNotIn('key', self::HIDDEN_FROM_CLIENT_KEYS)
            ->whereIn('key', PlatformSettingRegistry::keys())
            ->pluck('value', 'key')
            ->toArray();
    }

    public static function clearRuntimeCache(): void
    {
        self::$runtimeCache = null;

        // A cache outage must not fail the admin save that triggered this.
        try {
            Cache::forget('platform_settings');
        } catch (\Throwable) {
        }

        try {
            Cache::store('local')->forget('platform_settings');
        } catch (\Throwable) {
        }
    }

    protected static function booted(): void
    {
        static::saved(function () {
            self::clearRuntimeCache();
        });

        static::deleted(function () {
            self::clearRuntimeCache();
        });
    }
}
