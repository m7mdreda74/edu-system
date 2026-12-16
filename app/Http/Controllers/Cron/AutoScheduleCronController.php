<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cron;

use App\Application\Scheduling\Services\AutoScheduleLiveSessions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Daily top-up of auto-scheduled live sessions (14-day horizon).
 * Replaces the former write-on-read generation in student/teacher GETs.
 */
class AutoScheduleCronController extends Controller
{
    public function __invoke(AutoScheduleLiveSessions $service): JsonResponse
    {
        return response()->json([
            'success' => true,
            'sessions_created' => $service->ensureForAllTeachers(),
        ]);
    }
}
