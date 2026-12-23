<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Certificate\Services\CertificateService;
use App\Application\Payment\Services\PaymentService;
use App\Application\Quiz\Services\QuizService;
use App\Application\Scheduling\Services\SessionBookingService;
use App\Application\Subscription\Services\SubscriptionService;
use App\Domain\Academic\Models\AcademicTerm;
use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Academic\Models\Subject;
use App\Domain\Communication\Models\NotificationPreference;
use App\Domain\Learning\Models\GroupMaterial;
use App\Domain\Learning\Models\LearningResource;
use App\Domain\User\Models\User;
use App\Infrastructure\Payment\Gateways\FatoraGateway;
use App\Infrastructure\Payment\Gateways\SkipCashGateway;
use App\Infrastructure\Payment\Gateways\StripeGateway;
use App\Infrastructure\Payment\Gateways\TapGateway;
use App\Infrastructure\Payment\PaymentGatewayInterface;
use App\Infrastructure\Video\CloudflareStreamVideoProvider;
use App\Infrastructure\Video\VideoProviderInterface;
use App\Policies\LearningResourcePolicy;
use App\Policies\MaterialPolicy;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(QuizService::class);
        $this->app->singleton(CertificateService::class);
        $this->app->singleton(SessionBookingService::class);
        $this->app->singleton(SubscriptionService::class);

        $this->app->singleton(PaymentService::class);

        $this->app->singleton(PaymentGatewayInterface::class, function () {
            $gateway = config('services.payment.gateway', 'manual');

            // Fail closed: manual (Vodafone Cash review) is the only live
            // payment path and has no gateway object. Never silently fall
            // back to a real gateway for an unknown/manual configuration.
            return match ($gateway) {
                'skipcash' => new SkipCashGateway,
                'fatora' => new FatoraGateway,
                'stripe' => new StripeGateway,
                'tap' => new TapGateway,
                default => throw new \InvalidArgumentException(
                    "No payment gateway for '{$gateway}'; manual payments do not use a gateway."
                ),
            };
        });

        $this->app->singleton(VideoProviderInterface::class, CloudflareStreamVideoProvider::class);
    }

    public function boot(): void
    {
        // Surface N+1 regressions in local/testing instead of production.
        Model::preventLazyLoading(! $this->app->isProduction());

        // config:cache runs at Vercel build time (/vercel/build) while the
        // function runs from /var/task/user, so baked absolute view paths
        // point nowhere at runtime ("View [app] not found"). Re-resolve.
        config(['view.paths' => [resource_path('views')]]);

        // Same build-vs-runtime trap for the per-instance file cache:
        // config:cache bakes CACHE_LOCAL_PATH (or the storage_path default
        // under /vercel/build) at build time, and that directory does not
        // exist in the running function, so every settings read 500'd.
        // Re-resolve from the runtime env and make sure it exists.
        if ($this->app->isProduction()) {
            $localCachePath = (string) (env('CACHE_LOCAL_PATH') ?: '/tmp/cache-local');
            if (! is_dir($localCachePath)) {
                @mkdir($localCachePath, 0777, true);
            }
            config([
                'cache.stores.local.path' => $localCachePath,
                'cache.stores.local.lock_path' => $localCachePath,
                // Baked as 'default' when PERMISSION_CACHE_STORE only exists
                // in vercel.json runtime env; honor the runtime value.
                'permission.cache.store' => env('PERMISSION_CACHE_STORE', config('permission.cache.store')),
            ]);
        }

        self::configureUrlGeneration(
            $this->app->isProduction(),
            $this->app->runningInConsole(),
            config('app.url') ? (string) config('app.url') : null,
        );

        // No Vite::prefetch(): it inlined a ~28 KB script into every page
        // and then downloaded every page chunk (~2.5 MB) after load,
        // competing with the page the user actually opened. Inertia link
        // prefetch on the nav covers the pages users really go to next.
        // Admin reference-data caches (teaching-groups/users modals) must
        // not serve a stale teacher/subject/term list after an edit.
        $forgetReferenceCaches = static function (): void {
            Cache::forget('admin.teaching_groups_reference_data');
            Cache::forget('admin.users_reference_data');
        };
        foreach ([Subject::class, AcademicTerm::class, GradeLevel::class, User::class] as $model) {
            $model::saved($forgetReferenceCaches);
            $model::deleted($forgetReferenceCaches);
        }

        Gate::policy(GroupMaterial::class, MaterialPolicy::class);
        Gate::policy(LearningResource::class, LearningResourcePolicy::class);

        Event::listen(Login::class, function (Login $event): void {
            AuditLogger::record('auth.login', $event->user, [], $event->user);
        });

        Event::listen(Logout::class, function (Logout $event): void {
            AuditLogger::record('auth.logout', $event->user, [], $event->user);
        });

        Event::listen(Failed::class, function (Failed $event): void {
            AuditLogger::record('auth.login_failed', null, [
                'email_hash' => AuditLogger::hashValue($event->credentials['email'] ?? null),
            ]);
        });

        // No memoization here: the listener lives for the whole process
        // (queue workers included), so a cached preference would ignore
        // changes the user makes after the first notification.
        Event::listen(NotificationSending::class, function (NotificationSending $event): ?bool {
            if (! $event->notifiable instanceof User) {
                return null;
            }

            $type = NotificationPreference::typeFor($event->notification, $event->notifiable);
            $enabled = NotificationPreference::enabledFor($event->notifiable, $type, $event->channel);

            return $enabled ? null : false;
        });
    }

    /**
     * The platform is served from more than one production domain
     * (altafawwuq-one.vercel.app and almagd-gate.vercel.app). Forcing
     * APP_URL as the root on web requests made Vite assets point at the
     * other domain, which the same-origin CSP then blocked, leaving the
     * second domain unstyled. On the web, generated URLs and assets must
     * follow the current request host; only console/cron runs (which
     * build email and reminder links with no request to follow) keep
     * APP_URL as the root. HTTPS is forced either way in production.
     */
    public static function configureUrlGeneration(bool $isProduction, bool $runningInConsole, ?string $appUrl): void
    {
        if (! $isProduction) {
            return;
        }

        URL::forceScheme('https');

        if ($runningInConsole && $appUrl) {
            URL::forceRootUrl($appUrl);
        } else {
            URL::forceRootUrl(null);
        }
    }
}
