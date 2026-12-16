@php
    $allowedSiteThemes = ['royal', 'ocean', 'emerald', 'violet'];
    $siteTheme = data_get($page, 'props.settings.site_theme', 'royal');
    $siteTheme = in_array($siteTheme, $allowedSiteThemes, true) ? $siteTheme : 'royal';
    $cspNonce = request()->attributes->get('csp_nonce');
    $appName = data_get($page, 'props.settings.platform_name') ?: config('app.name', 'بوابة المجد التعليمية');
    $metaDescription = data_get($page, 'props.settings.meta_description')
        ?: 'بوابة المجد التعليمية — منصة تعليمية قطرية تربط الطالب بأفضل المعلمين: حصص شرح وبث مباشر ومتابعة مستمرة للمناهج الوزارية والدولية.';
    $canonicalUrl = url()->current();
    $ogImage = asset('images/logo-icon-192.png');
    // Auth/dashboard/checkout/error surfaces must never be indexed.
    $noIndexPrefixes = ['admin', 'teacher', 'student', 'parent', 'dashboard', 'login', 'register', 'checkout', 'chat', 'profile', 'live-sessions', 'password', 'confirm-password', 'verify-email', 'forgot-password', 'reset-password'];
    $firstSegment = request()->segment(1);
    $isNoIndex = $firstSegment !== null && in_array($firstSegment, $noIndexPrefixes, true);
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl" data-site-theme="{{ $siteTheme }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="{{ $metaDescription }}">
        <meta name="theme-color" content="#05080f">
        <meta name="color-scheme" content="dark">
        @if ($isNoIndex)
            <meta name="robots" content="noindex, nofollow">
        @endif
        <link rel="canonical" href="{{ $canonicalUrl }}">
        <!-- Open Graph / Twitter defaults; public pages may override via Inertia Head -->
        <meta property="og:site_name" content="{{ $appName }}">
        <meta property="og:type" content="website">
        <meta property="og:locale" content="ar_QA">
        <meta property="og:title" content="{{ $appName }}">
        <meta property="og:description" content="{{ $metaDescription }}">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:image" content="{{ $ogImage }}">
        <meta name="twitter:card" content="summary">
        <meta name="twitter:title" content="{{ $appName }}">
        <meta name="twitter:description" content="{{ $metaDescription }}">
        <meta name="twitter:image" content="{{ $ogImage }}">
        <!-- Favicon & Brand Icons -->
        <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
        <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/logo-icon-192.png') }}">
        <link rel="icon" type="image/svg+xml" href="{{ asset('images/logo.svg') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/logo-icon-192.png') }}">

        <title inertia>{{ $appName }}</title>

        <!-- Unified Dark Mode Enforcer -->
        <script nonce="{{ $cspNonce }}">
            document.documentElement.classList.add('dark');
            localStorage.setItem('theme', 'dark');
        </script>

        <!-- Fonts: keep the Arabic and Latin families consistent across all layouts. -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;500;600;700;800;900&family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">

        <!-- Scripts -->
        @routes(null, $cspNonce)
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased bg-surface-950 text-white">
        @inertia
    </body>
</html>
