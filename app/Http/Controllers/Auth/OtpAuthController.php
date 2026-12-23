<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\User\Models\User;
use App\Http\Controllers\Controller;
use App\Services\WhatsAppOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class OtpAuthController extends Controller
{
    private const MAX_VERIFY_ATTEMPTS = 5;

    public static function deliveryConfigured(): bool
    {
        return app()->environment(['local', 'testing'])
            || app(WhatsAppOtpService::class)->configured()
            || (bool) (config('services.otp.webhook_url') ?: env('OTP_DELIVERY_WEBHOOK_URL'));
    }

    public function sendOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:8', 'max:20'],
        ], [
            'phone.required' => 'رقم الجوال يجب أن يكون 8 أرقام.',
            'phone.min'      => 'رقم الجوال يجب أن يكون 8 أرقام.',
        ]);

        $normalizedPhone = $this->normalizePhone(trim($validated['phone']));
        $localDigits = str_starts_with($normalizedPhone, '974') ? substr($normalizedPhone, 3) : $normalizedPhone;
        if (strlen($localDigits) !== 8 || ! ctype_digit($localDigits)) {
            return response()->json(['success' => false, 'message' => 'رقم الجوال يجب أن يكون 8 أرقام.'], 422);
        }

        // Fail closed: without a real delivery channel the code must never
        // be disclosed in the response (C1).
        if (! self::deliveryConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'خدمة رمز التحقق غير متاحة حالياً. يرجى تسجيل الدخول بكلمة المرور.',
            ], 503);
        }

        $throttleKey = 'otp_send:' . $normalizedPhone;
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return response()->json([
                'success' => false,
                'message' => "تم تجاوز حد إرسال الرسائل. يرجى المحاولة بعد {$seconds} ثانية.",
            ], 429);
        }
        RateLimiter::hit($throttleKey, 300);

        $code = app()->environment(['local', 'testing']) ? '123456' : (string) random_int(100000, 999999);

        // Deliver before storing so a failed send leaves no usable code.
        if (! app()->environment(['local', 'testing']) && ! $this->deliver($normalizedPhone, $code)) {
            return response()->json([
                'success' => false,
                'message' => 'تعذر إرسال رمز التحقق حالياً. يرجى المحاولة لاحقاً.',
            ], 503);
        }

        // Store only a hash; single-use, attempt-capped (see verifyOtp).
        $payload = ['hash' => Hash::make($code), 'attempts' => 0];
        Cache::put('otp_code_' . $normalizedPhone, $payload, now()->addMinutes(5));
        $request->session()->put('otp_code_' . $normalizedPhone, $payload);

        return response()->json([
            'success' => true,
            'message' => 'تم إرسال رمز التحقق المكون من 6 أرقام إلى رقم الجوال.',
        ]);
    }

    public function verifyOtp(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'phone'    => ['required', 'string', 'min:8', 'max:20'],
            'code'     => ['required', 'string', 'min:4', 'max:10'],
            'role'     => ['nullable', 'string', 'in:parent,student'],
            'name'     => ['nullable', 'string', 'max:100'],
            'remember' => ['nullable', 'boolean'],
        ], [
            'phone.required' => 'رقم الجوال يجب أن يكون 8 أرقام.',
            'code.required'  => 'يرجى إدخال رمز التحقق (OTP).',
        ]);

        $normalizedPhone = $this->normalizePhone(trim($validated['phone']));
        $code = trim($validated['code']);
        $key = 'otp_code_' . $normalizedPhone;

        $payload = Cache::get($key) ?? $request->session()->get($key);
        $isValid = false;
        if (is_array($payload) && isset($payload['hash'])) {
            if ((int) ($payload['attempts'] ?? 0) >= self::MAX_VERIFY_ATTEMPTS) {
                Cache::forget($key);
                $request->session()->forget($key);
                return response()->json([
                    'success' => false,
                    'message' => 'تم تجاوز عدد محاولات التحقق. يرجى إعادة إرسال الرمز.',
                ], 429);
            }
            $isValid = Hash::check($code, (string) $payload['hash']);
            if (! $isValid) {
                $payload['attempts'] = (int) ($payload['attempts'] ?? 0) + 1;
                if ($payload['attempts'] >= self::MAX_VERIFY_ATTEMPTS) {
                    Cache::forget($key);
                    $request->session()->forget($key);
                } else {
                    Cache::put($key, $payload, now()->addMinutes(5));
                    $request->session()->put($key, $payload);
                }
            }
        }

        if (! $isValid) {
            return response()->json([
                'success' => false,
                'message' => 'رمز التحقق غير صحيح أو انتهت صلاحيته. يرجى إعادة الإرسال.',
            ], 422);
        }

        Cache::forget($key);
        $request->session()->forget($key);

        // Exact match on canonical variants only — never a suffix LIKE (C1).
        $local = str_starts_with($normalizedPhone, '974') ? substr($normalizedPhone, 3) : $normalizedPhone;
        $candidates = User::whereIn('phone', ['+' . $normalizedPhone, $normalizedPhone, $local])->get();
        $user = $candidates->firstWhere('phone', '+' . $normalizedPhone)
            ?? $candidates->firstWhere('phone', $normalizedPhone)
            ?? $candidates->firstWhere('phone', $local);

        if ($user && ($user->isAdmin() || $user->isTeacher())) {
            // OTP is a parent/student channel; privileged accounts use password.
            return response()->json([
                'success' => false,
                'message' => 'تسجيل الدخول برمز التحقق متاح لأولياء الأمور والطلاب فقط.',
            ], 403);
        }

        if (! $user) {
            $roleName = $validated['role'] ?? 'parent';
            $name = ! empty($validated['name']) ? $validated['name'] : ($roleName === 'parent' ? 'ولي أمر جديد' : 'طالب جديد');
            $user = User::create([
                'name'      => $name,
                'email'     => 'user_' . substr($normalizedPhone, -8) . '_' . Str::random(6) . '@almagd.edu',
                'phone'     => '+' . $normalizedPhone,
                'password'  => Hash::make(Str::random(24)),
                'is_active' => true,
            ]);
            // Fabricated address is NOT verified (L7).
            $user->forceFill(['email_verified_at' => null])->save();
            $user->assignRole($roleName);
        }

        if (! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'هذا الحساب معطل حالياً. يرجى التواصل مع الإدارة.',
            ], 403);
        }

        // Remember-me is opt-in only (L7).
        Auth::login($user, (bool) ($validated['remember'] ?? false));
        $request->session()->regenerate();

        $redirectUrl = route('dashboard');
        if ($user->isParent()) {
            $redirectUrl = route('parent.dashboard');
        }
        $intendedUrl = redirect()->getIntendedUrl();
        if ($intendedUrl && ! $this->intendedAllowedFor($user, $intendedUrl)) {
            $request->session()->forget('url.intended');
            $intendedUrl = null;
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success'      => true,
                'redirect_url' => $intendedUrl ?: $redirectUrl,
                'user'         => [
                    'id'   => $user->id,
                    'name' => $user->name,
                    'role' => $user->getRoleNames()->first() ?? 'student',
                ],
            ]);
        }

        return redirect()->intended($redirectUrl);
    }

    private function intendedAllowedFor(User $user, string $url): bool
    {
        $path = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');
        foreach (['/admin' => 'isAdmin', '/teacher' => 'isTeacher', '/parent' => 'isParent'] as $prefix => $method) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $user->{$method}();
            }
        }
        if ($path === '/dashboard') {
            return $user->isStudent();
        }
        return true;
    }

    private function deliver(string $phone, string $code): bool
    {
        $whatsApp = app(WhatsAppOtpService::class);
        if ($whatsApp->enabled()) {
            // Enabled but incomplete or failing: fail closed instead of
            // silently falling back, so a broken WhatsApp setup is visible.
            return $whatsApp->send($phone, $code);
        }

        $url = (string) (config('services.otp.webhook_url') ?: env('OTP_DELIVERY_WEBHOOK_URL'));
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            return false;
        }
        try {
            $http = Http::timeout(5)->connectTimeout(3)->acceptJson();
            $token = (string) (config('services.otp.webhook_token') ?: env('OTP_DELIVERY_WEBHOOK_TOKEN'));
            if ($token !== '') {
                $http = $http->withToken($token);
            }
            return $http->post($url, ['phone' => '+' . $phone, 'code' => $code])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 8) {
            return '974' . $digits;
        }
        return $digits;
    }
}
