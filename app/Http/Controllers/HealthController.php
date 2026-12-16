<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // L1: public response is minimal; dependency detail requires the
        // cron secret, and the public path performs no cache writes.
        $secret = (string) config('services.vercel.cron_secret', '');
        $provided = (string) $request->bearerToken();
        if ($secret === '' || $provided === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['status' => 'ok']);
        }

        $healthy = true;
        $checks = [];
        try {
            DB::select('SELECT 1');
            $checks['database'] = 'ok';
        } catch (Throwable) {
            $healthy = false;
            $checks['database'] = 'error';
        }
        try {
            $checks['cache'] = Cache::get('health_check') !== null || Cache::put('health_check', true, 30) ? 'ok' : 'error';
        } catch (Throwable) {
            $healthy = false;
            $checks['cache'] = 'error';
        }

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'checks' => $checks,
            'time' => now()->toIso8601String(),
        ], $healthy ? 200 : 503);
    }
}
