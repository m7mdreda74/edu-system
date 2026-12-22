<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Require a recent password confirmation before mutating admin state in production. */
final class RequireSensitiveAdminPassword
{
    public static function enforced(): bool
    {
        return config('app.env') === 'production'
            || filter_var(config('auth.sensitive_admin_password_always', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function timeout(): int
    {
        return max(60, (int) config('auth.sensitive_admin_password_timeout', 900));
    }

    /** Unix timestamp until which the session's confirmation stays valid, if any. */
    public static function confirmedUntil(Request $request): ?int
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return $confirmedAt > 0 ? $confirmedAt + self::timeout() : null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::enforced()) {
            return $next($request);
        }

        // M5: safe methods pass except sensitive exfiltration GETs
        // (exports, receipts, audit logs), which need fresh confirmation.
        $sensitiveGetRoutes = [
            'admin.reports.export.excel',
            'admin.reports.export.pdf',
            'admin.payments.receipt',
            'admin.payouts.receipt',
            'admin.users.audit-logs',
        ];
        if ($request->isMethodSafe()
            && ! in_array($request->route()?->getName(), $sensitiveGetRoutes, true)) {
            return $next($request);
        }

        $confirmedUntil = self::confirmedUntil($request);
        if ($confirmedUntil !== null && now()->timestamp <= $confirmedUntil) {
            return $next($request);
        }

        // Inertia mutations must not be redirected to the confirm page: the
        // redirect drops the original POST/PUT/DELETE, so the admin had to
        // repeat the whole operation after confirming. A 423 lets the
        // frontend prompt for the password in place and replay the exact
        // visit once, after a successful confirmation.
        if ($request->expectsJson() || $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'يجب تأكيد كلمة المرور قبل تنفيذ هذا الإجراء الإداري.',
                'redirect' => route('password.confirm'),
            ], 423);
        }

        return redirect()->guest(route('password.confirm'));
    }
}
