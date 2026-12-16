<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // The Blade shell and Ziggy both need a tiny inline bootstrap script.
        // Give only those scripts a per-request nonce instead of weakening the
        // policy with `unsafe-inline` in script-src.
        $nonce = base64_encode(random_bytes(16));
        $request->attributes->set('csp_nonce', $nonce);
        Vite::useCspNonce($nonce);

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($request, $nonce));
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        $jitsiOrigin = $this->jitsiOrigin();

        $response->headers->set(
            'Permissions-Policy',
            sprintf('camera=(self "%s"), microphone=(self "%s"), geolocation=()', $jitsiOrigin, $jitsiOrigin),
        );
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');
        $response->headers->remove('X-Powered-By');

        // PHP can add this header after the framework response is prepared.
        // Remove it where the active SAPI exposes header_remove as well.
        if (function_exists('header_remove')) {
            header_remove('X-Powered-By');
        }

        if ($request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000; includeSubDomains',
            );
        }

        return $response;
    }

    private function jitsiOrigin(): string
    {
        $domain = trim((string) config('services.jitsi.domain', 'meet.jit.si'));

        return str_starts_with($domain, 'http://') || str_starts_with($domain, 'https://')
            ? rtrim($domain, '/')
            : 'https://' . trim($domain, '/');
    }

    private function contentSecurityPolicy(Request $request, string $nonce): string
    {
        $jitsiOrigin = $this->jitsiOrigin();

        // L2: vercel.live tooling origins only outside production.
        // 'unsafe-eval' retained: the Vue/Inertia runtime still evaluates
        // compiled templates in places; removing it needs a frontend audit.
        $vercelLive = app()->environment('production') ? '' : ' https://vercel.live https://*.vercel.live';
        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
            "script-src 'self' 'unsafe-eval' 'nonce-{$nonce}' {$jitsiOrigin} https://challenges.cloudflare.com{$vercelLive}",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com{$vercelLive}",
            "font-src 'self' data: https://fonts.gstatic.com{$vercelLive}",
            "img-src 'self' data: blob: https:",
            "media-src 'self' blob: https:",
            "connect-src 'self' {$jitsiOrigin} wss://{$this->jitsiHost()} https://challenges.cloudflare.com https://vercel.com https://*.vercel.com{$vercelLive} https://*.vercel-storage.com wss://*.pusher.com https://*.pusher.com",
            "frame-src 'self' {$jitsiOrigin} https://www.youtube-nocookie.com https://www.youtube.com https://player.vimeo.com{$vercelLive}",
            "child-src 'self' {$jitsiOrigin} https://www.youtube-nocookie.com https://player.vimeo.com{$vercelLive}",
            "worker-src 'self' blob:",
            "manifest-src 'self'",
        ];

        if ($request->isSecure() && app()->environment('production')) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    private function jitsiHost(): string
    {
        $origin = $this->jitsiOrigin();
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'meet.jit.si';
    }
}
