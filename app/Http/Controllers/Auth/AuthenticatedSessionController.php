<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'otpAvailable' => OtpAuthController::deliveryConfigured(),
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        /** @var \App\Domain\User\Models\User $user */
        $user = Auth::user();

        $intendedUrl = redirect()->getIntendedUrl();

        // QA-M10: never send a user back to another role's area (403 page);
        // fall through to their own dashboard instead.
        if ($intendedUrl && ! $this->intendedAllowedFor($user, $intendedUrl)) {
            $request->session()->forget('url.intended');
        }

        if ($user->isAdmin()) {
            return redirect()->intended(route('admin.dashboard', absolute: false));
        }

        if ($user->isTeacher()) {
            return redirect()->intended(route('teacher.dashboard', absolute: false));
        }

        if ($user->isParent()) {
            return redirect()->intended(route('parent.dashboard', absolute: false));
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        $guard = Auth::guard('web');

        // QA-C1: a remember-me cookie must not resurrect the session after
        // logout. Rotate the token, drop DB sessions, and explicitly expire
        // both the session and recaller cookies on the response.
        $recaller = method_exists($guard, 'getRecallerName') ? $guard->getRecallerName() : null;
        $guard->logout();
        if ($user) {
            \App\Support\SessionRevoker::revokeAll($user);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $response = redirect('/');
        // Session cookie itself is replaced by the invalidated session;
        // explicitly expire only the remember-me recaller.
        if ($recaller) {
            $response->headers->clearCookie($recaller, (string) config('session.path', '/'), config('session.domain'));
        }

        return $response;
    }

    private function intendedAllowedFor(\App\Domain\User\Models\User $user, string $url): bool
    {
        $path = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');
        foreach (['/admin' => 'isAdmin', '/teacher' => 'isTeacher', '/parent' => 'isParent'] as $prefix => $method) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $user->{$method}();
            }
        }
        return $path !== '/dashboard' || $user->isStudent();
    }
}
