<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Academic\Models\GradeLevel;
use App\Domain\Settings\Models\PlatformSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** Settings keys read from shared props on every page (layouts/theme). */
    private const SHARED_SETTING_KEYS = [
        'platform_name', 'site_theme', 'contact_email', 'contact_phone',
        'whatsapp_url', 'navbar_links', 'footer_links', 'footer_social_links',
        'footer_desc', 'welcome_popup_active', 'welcome_popup_title',
        'welcome_popup_item1_label', 'welcome_popup_item1_url',
        'welcome_popup_item2_label', 'welcome_popup_item2_url',
        'welcome_popup_item3_label', 'welcome_popup_item3_url',
        'welcome_popup_item4_label', 'welcome_popup_item4_url',
        'welcome_popup_item5_label', 'welcome_popup_item5_url',
        'welcome_popup_item6_label', 'welcome_popup_item6_url',
        'welcome_popup_bottom_label', 'welcome_popup_bottom_url',
    ];

    /**
     * Public-page content keys (Home / About / Contact / OurApps /
     * StudentsResults). These are the heavy JSON blobs; sending them with
     * every login/admin/teacher/student page added ~20 KB to each payload
     * for content those pages never render.
     */
    private const PUBLIC_SETTING_KEYS = [
        'home_hero_badge', 'home_hero_title', 'home_hero_subtitle',
        'home_hero_desc', 'home_hero_btn1', 'home_hero_btn2', 'home_features',
        'home_results', 'home_why_choose_us', 'home_youtube_videos',
        'home_youtube_visible', 'home_faqs', 'home_cta_title', 'home_cta_desc',
        'home_cta_btn', 'about_title', 'about_badge', 'about_desc',
        'about_values', 'about_pillars', 'contact_badge', 'contact_title',
        'app_badge', 'app_title', 'app_desc', 'app_win_url', 'app_mac_url',
        'app_ios_url', 'app_android_url', 'app_huawei_url',
    ];

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Shared props available on EVERY Vue page via usePage().props
     * Keep this lean — only data needed on every request.
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $needsGradeLevels = $request->routeIs('register', 'admin.users');
        $isPublicPage = $request->routeIs(
            'home', 'grades.*', 'subjects.teachers', 'teachers.*',
            'about', 'contact', 'our_apps', 'students_results',
        );

        return [
            ...parent::share($request),

            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                    'avatar' => $user->avatar,
                    'grade_level' => $user->grade_level,
                    // From the (usually already loaded) roles relation; the
                    // old per-user DB-cache entry cost a cache round trip on
                    // every request and could serve stale roles for 5 min.
                    'roles' => $user->getRoleNames()->toArray(),

                    // Public teacher profile — needed by the profile form.
                    'headline' => $user->headline,
                    'bio' => $user->bio,
                    'intro_video_url' => $user->intro_video_url,
                    'intro_video_thumbnail' => $user->intro_video_thumbnail,
                    'years_experience' => $user->years_experience,
                ] : null,

                // Lets the admin UI prompt for password confirmation before
                // a sensitive mutation is sent, then replay it once after
                // confirming instead of losing the operation to a redirect.
                'password_confirmation' => [
                    'required' => $user !== null
                        && RequireSensitiveAdminPassword::enforced()
                        && $user->getRoleNames()->contains('admin'),
                    'confirmed_until' => $user !== null
                        ? RequireSensitiveAdminPassword::confirmedUntil($request)
                        : null,
                ],
            ],

            // Flash messages (success/error from controller redirects)
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],

            // Only the settings keys layouts/pages actually read via
            // page.props.settings (grepped in resources/js: AppLayout,
            // DashboardLayout, WelcomePopup, app.js theme, public pages).
            // Admin settings screens receive dbSettings from their own
            // controllers. Values still come from the 6h cached registry.
            'settings' => fn () => array_intersect_key(
                PlatformSetting::getAllCached(),
                array_flip($isPublicPage
                    ? [...self::SHARED_SETTING_KEYS, ...self::PUBLIC_SETTING_KEYS]
                    : self::SHARED_SETTING_KEYS),
            ),

            // Only registration and admin user management render this list.
            // Sharing it from every dashboard request still performs a cache-store
            // lookup on every page when the database cache driver is configured.
            'grade_levels' => $needsGradeLevels
                ? fn () => Cache::store('local')->remember(
                    // Versioned so deployments never reuse a pre-stage/track payload.
                    // Per-instance store: avoids a cross-region Redis round
                    // trip; grade levels change rarely and 1h bounds staleness.
                    'shared.active_grade_levels.v2',
                    now()->addHour(),
                    fn () => GradeLevel::where('is_active', true)
                        ->select('id', 'key', 'name', 'name_en', 'stage', 'track')
                        ->orderByRaw("CASE stage WHEN 'primary' THEN 1 WHEN 'preparatory' THEN 2 WHEN 'secondary' THEN 3 ELSE 4 END")
                        ->orderBy('id')
                        ->get()
                        ->toArray(),
                )
                : [],

        ];
    }
}
