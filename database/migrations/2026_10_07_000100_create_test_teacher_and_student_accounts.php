<?php

declare(strict_types=1);

use Database\Seeders\TestAccountsSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Seeds full teacher and enrolled student test accounts with assignments, schedules, and materials.
     */
    public function up(): void
    {
        // C2: destructive/demo seeding must never run outside local/testing.
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        $seeder = app(TestAccountsSeeder::class);
        $seeder->run();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Non-destructive test accounts migration
    }
};
