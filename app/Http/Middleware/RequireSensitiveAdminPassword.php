<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Require a recent password confirmation before mutating admin state in production. */
final class RequireSensitiveAdminPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        $enforced = config('app.env') === 'production'
            || filter_var(config('auth.sensitive_admin_password_always', false), FILTER_VALIDATE_BOOLEAN);
        if (! $enforced) {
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

        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        $timeout = max(60, (int) config('auth.sensitive_admin_password_timeout', 900));

        if ($confirmedAt > 0 && now()->timestamp - $confirmedAt <= $timeout) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'يجب تأكيد كلمة المرور قبل تنفيذ هذا الإجراء الإداري.',
                'redirect' => route('password.confirm'),
            ], 423);
        }

        return redirect()->guest(route('password.confirm'));
    }
}
