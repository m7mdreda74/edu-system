<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cron;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;

/**
 * Daily pruning of old audit logs and expired sessions.
 * The Laravel scheduler never runs on Vercel, so these run via cron HTTP.
 */
class PruneCronController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $audit = Artisan::call('audit:prune-old-logs');
        $sessions = Artisan::call('sessions:prune-expired');

        return response()->json([
            'success' => $audit === 0 && $sessions === 0,
            'audit_prune_exit' => $audit,
            'sessions_prune_exit' => $sessions,
        ]);
    }
}
