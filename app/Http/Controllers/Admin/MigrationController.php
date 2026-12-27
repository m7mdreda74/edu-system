<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;

/**
 * Production migrations are disabled at build time
 * (scripts/vercel-migrate.php), so pending additive migrations are applied
 * explicitly by an admin through this endpoint. It sits inside the
 * role:admin + admin.sensitive (password confirmation) route group.
 */
class MigrationController extends Controller
{
    public function run(): JsonResponse
    {
        $status = Artisan::call('migrate', ['--force' => true]);

        return response()->json([
            'ok' => $status === 0,
            'output' => trim(Artisan::output()),
        ], $status === 0 ? 200 : 500);
    }
}
