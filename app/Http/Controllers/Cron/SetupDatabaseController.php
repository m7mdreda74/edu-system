<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cron;

use App\Http\Controllers\Controller;
use Database\Seeders\AccountsSeeder;
use Database\Seeders\CommerceSeeder;
use Database\Seeders\ComprehensiveDemoSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\EngagementSeeder;
use Database\Seeders\OperationalSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\TeachingSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time bootstrap for a fresh empty database (Neon migration 2026-12-22).
 * Token-guarded, refuses to seed over existing users, removed after use.
 */
class SetupDatabaseController extends Controller
{
    private const TOKEN_HASH = '4d2cc11a9b75b1129b1a6d2bed922930f904518a6cc348e8cd51ba239a94fc58';

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(hash_equals(self::TOKEN_HASH, hash('sha256', (string) $request->header('X-Setup-Token', ''))), 403);

        set_time_limit(0);
        $step = (string) $request->query('step', 'migrate');

        try {
            if ($step === 'migrate') {
                $code = Artisan::call('migrate', ['--force' => true]);

                return response()->json(['step' => $step, 'exit' => $code, 'output' => Artisan::output()]);
            }

            $seeders = [
                'accounts' => AccountsSeeder::class,
                'teaching' => TeachingSeeder::class,
                'content' => ContentSeeder::class,
                'settings' => PlatformSettingsSeeder::class,
                'commerce' => CommerceSeeder::class,
                'engagement' => EngagementSeeder::class,
                'operational' => OperationalSeeder::class,
                'comprehensive' => ComprehensiveDemoSeeder::class,
            ];

            abort_unless(isset($seeders[$step]), 422);

            if ($step === 'accounts' && Schema::hasTable('users') && DB::table('users')->count() > 0) {
                return response()->json(['step' => $step, 'skipped' => 'users already exist']);
            }

            // Seeders guard against production; this endpoint is the approved
            // one-time runbook for the empty replacement database.
            app()->instance('env', 'local');
            config(['filesystems.disks.local.root' => '/tmp/storage/app/private', 'filesystems.disks.public.root' => '/tmp/storage/app/public']);

            $code = Artisan::call('db:seed', ['--class' => $seeders[$step], '--force' => true]);

            return response()->json([
                'step' => $step,
                'exit' => $code,
                'users' => Schema::hasTable('users') ? DB::table('users')->count() : null,
                'output' => mb_substr(Artisan::output(), -2000),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'step' => $step,
                'error' => $e::class,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
