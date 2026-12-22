<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Driver-aware lookup of the alert_key inside notifications.data.
 *
 * The column is TEXT (Laravel's default notifications schema), so the
 * `data->alert_key` JSON selector only works where the engine accepts it
 * on text (MySQL, SQLite). Postgres rejects `"data"->>'alert_key'` on a
 * text column (SQLSTATE 42883), which 500s every cron run that has due
 * reminders to dedupe; cast to jsonb there instead.
 */
final class NotificationAlertKey
{
    /**
     * @template TBuilder of QueryBuilder|EloquentBuilder|Relation
     *
     * @param  TBuilder  $query
     * @param  array<int, string>  $keys
     * @return TBuilder
     */
    public static function whereIn($query, array $keys)
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $placeholders = implode(', ', array_fill(0, count($keys), '?'));

            return $query->whereRaw("(data::jsonb)->>'alert_key' in ({$placeholders})", $keys);
        }

        return $query->whereIn('data->alert_key', $keys);
    }

    /**
     * @template TBuilder of QueryBuilder|EloquentBuilder|Relation
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereEquals($query, string $key)
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            return $query->whereRaw("(data::jsonb)->>'alert_key' = ?", [$key]);
        }

        return $query->where('data->alert_key', $key);
    }
}
