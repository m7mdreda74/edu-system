<?php

declare(strict_types=1);

use App\Support\Notifications\NotificationAlertKey;
use Illuminate\Support\Facades\DB;

/*
 * notifications.data is TEXT. Postgres rejects "data"->>'alert_key' on a
 * text column, which 500'd the live-session-reminders cron whenever a
 * reminder was due after the move to Neon. The pgsql path must cast.
 */
it('casts notifications.data to jsonb for alert_key lookups on pgsql', function (): void {
    $previous = config('database.default');
    config(['database.default' => 'pgsql']);

    try {
        $inSql = NotificationAlertKey::whereIn(DB::table('notifications'), ['a', 'b'])->toSql();
        $equalsSql = NotificationAlertKey::whereEquals(DB::table('notifications'), 'a')->toSql();
    } finally {
        config(['database.default' => $previous]);
    }

    expect($inSql)->toContain("(data::jsonb)->>'alert_key' in (?, ?)")
        ->and($equalsSql)->toContain("(data::jsonb)->>'alert_key' = ?");
});

it('keeps the JSON selector on sqlite', function (): void {
    $sql = NotificationAlertKey::whereIn(DB::table('notifications'), ['a'])->toSql();

    expect($sql)->toContain("json_extract")
        ->and($sql)->not->toContain('::jsonb');
});
