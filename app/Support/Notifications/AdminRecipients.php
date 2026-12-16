<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Domain\User\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Admin fan-out recipient list, cached briefly so notification paths do not
 * re-run the Spatie role join on every booking/payment/session event.
 * A newly created/removed admin is reflected within the TTL.
 */
class AdminRecipients
{
    public const CACHE_KEY = 'notifications.admin_recipients';

    /** @return Collection<int, User> */
    public static function get(): Collection
    {
        return Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(5),
            fn (): Collection => User::role('admin')->get(['id', 'name', 'email']),
        );
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
