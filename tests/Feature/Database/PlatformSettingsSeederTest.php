<?php

declare(strict_types=1);

use App\Domain\Academic\Models\GradeLevel;
use Database\Seeders\PlatformSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('never invents a Vodafone Cash receiving number', function (): void {
    $missing = GradeLevel::query()->orderBy('id')->firstOrFail();
    $configured = GradeLevel::query()->orderBy('id')->skip(1)->firstOrFail();

    $missing->update(['vodafone_cash_number' => null]);
    $configured->update(['vodafone_cash_number' => '01005556677']);

    $this->seed(PlatformSettingsSeeder::class);

    // Checkout stays blocked for the unconfigured grade until the admin
    // enters the real receiving number; configured numbers are untouched.
    expect($missing->fresh()->vodafone_cash_number)->toBeNull()
        ->and($configured->fresh()->vodafone_cash_number)->toBe('01005556677');
});

it('clears seeded demo Vodafone numbers and renames stored homework titles', function (): void {
    $demo = GradeLevel::query()->orderBy('id')->firstOrFail();
    $real = GradeLevel::query()->orderBy('id')->skip(1)->firstOrFail();
    $demo->update(['vodafone_cash_number' => '01090000012']);
    $real->update(['vodafone_cash_number' => '01005556677']);

    $worksheetId = DB::table('worksheets')->insertGetId([
        'title' => 'واجب درس تجريبي',
        'file_path' => '/storage/worksheets/demo.pdf',
        'type' => 'homework',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require database_path(
        'migrations/2026_12_28_000100_clear_demo_vodafone_numbers_and_homework_titles.php'
    );
    $migration->up();

    expect($demo->fresh()->vodafone_cash_number)->toBeNull()
        ->and($real->fresh()->vodafone_cash_number)->toBe('01005556677')
        ->and(DB::table('worksheets')->where('id', $worksheetId)->value('title'))
        ->toBe('تقييم درس تجريبي');
});
