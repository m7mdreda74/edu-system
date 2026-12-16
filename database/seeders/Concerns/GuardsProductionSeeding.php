<?php

declare(strict_types=1);

namespace Database\Seeders\Concerns;

use RuntimeException;

/**
 * C2: demo/test seeders create known-password accounts (and one truncates
 * ~30 tables). They must never run against a real environment by accident.
 */
trait GuardsProductionSeeding
{
    protected function guardProductionSeeding(bool $destructive = false): void
    {
        if (app()->environment(['local', 'testing'])) {
            return;
        }

        // Non-destructive reference-data seeders may be run deliberately via
        // an explicit env opt-in; destructive/known-credential seeders may not.
        if (! $destructive && filter_var(env('ALLOW_PRODUCTION_SEEDING', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        throw new RuntimeException(
            static::class . ' is disabled outside local/testing: it seeds demo/test data or known credentials. '
            . 'Provision production data through an approved runbook with unique credentials.'
        );
    }
}
