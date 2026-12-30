@php
    $allowedSiteThemes = ['royal', 'ocean', 'emerald', 'violet'];
    $siteTheme = data_get($page, 'props.settings.site_theme', 'royal');
    $siteTheme = in_array($siteTheme, $allowedSiteThemes, true) ? $siteTheme : 'royal';
    $cspNonce = request()->attributes->get('csp_nonce');
    $appName = data_get($page, 'props.settings.platform_name') ?: config('app.name', 'بوابة المجد التعليمية');
    $metaDescription = data_get($page, 'props.settings.meta_description')
        ?: 'بوابة المجد التعليمية — منصة تعليمية قطرية تربط الطالب بأفضل المعلمين: حصص شرح وبث مباشر ومتابعة مستمرة للمناهج الوزارية والدولية.';
    // Canonical domain: every mirror (altafawwuq-one, altafawwuq, ...) points
    // search engines at the one public domain so ranking consolidates there.
    $canonicalBase = 'https://almagd-gate.vercel.app';
    $canonicalPath = trim(request()->path(), '/');
    $canonicalUrl = $canonicalBase.($canonicalPath === '' ? '/' : '/'.$canonicalPath);
    $ogImage = $canonicalBase.'/images/logo-icon.png';
    // Server-rendered per-page SEO so crawlers that do not run JS still see a
    // distinct Arabic title/description for every public page.
    $seoPages = [
        '' => ['بوابة المجد التعليمية — منصة تعليمية قطرية للمناهج الوزارية والدولية', $metaDescription],
        'teachers' => ['المعلمون | بوابة المجد التعليمية', 'تعرّف على معلمي بوابة المجد التعليمية واختر المعلم المناسب لصفّك ومادتك: حصص شرح وبث مباشر ومتابعة مستمرة.'],
        'grades' => ['الصفوف الدراسية | بوابة المجد التعليمية', 'تصفّح الصفوف الدراسية في بوابة المجد التعليمية من الابتدائي إلى الثانوي، واختر صفّك لعرض المواد والمعلمين المتاحين.'],
        'about' => ['من نحن | بوابة المجد التعليمية', 'بوابة المجد التعليمية منصة تعليمية قطرية تربط الطالب بأفضل المعلمين للمناهج الوزارية والدولية مع متابعة مستمرة.'],
        'contact' => ['تواصل معنا | بوابة المجد التعليمية', 'تواصل مع فريق بوابة المجد التعليمية للاستفسار عن التسجيل والحصص والاشتراكات.'],
        'our-apps' => ['تطبيقاتنا | بوابة المجد التعليمية', 'تابع دروسك وحصصك المباشرة من أي مكان مع بوابة المجد التعليمية.'],
        'students-results' => ['نتائج الطلاب | بوابة المجد التعليمية', 'نتائج وإنجازات طلاب بوابة المجد التعليمية في مختلف الصفوف والمواد.'],
        'login' => ['تسجيل الدخول | بوابة المجد التعليمية', 'سجّل دخولك إلى حسابك في بوابة المجد التعليمية لمتابعة حصصك ودروسك.'],
        'register' => ['إنشاء حساب | بوابة المجد التعليمية', 'أنشئ حسابك في بوابة المجد التعليمية وابدأ التعلم مع أفضل المعلمين للمناهج الوزارية والدولية.'],
        'forgot-password' => ['نسيت كلمة المرور | بوابة المجد التعليمية', 'استعد الوصول إلى حسابك في بوابة المجد التعليمية عبر رابط إعادة تعيين كلمة المرور.'],
    ];
    $seoTitle = $appName;
    $seoDescription = $metaDescription;
    if (isset($seoPages[$canonicalPath])) {
        [$seoTitle, $seoDescription] = $seoPages[$canonicalPath];
    } elseif (str_starts_with($canonicalPath, 'grades/')) {
        $gradeName = trim((string) data_get($page, 'props.grade.name', ''));
        $seoTitle = ($gradeName !== '' ? "مواد ومعلمو {$gradeName}" : 'مواد ومعلمو الصف').' | بوابة المجد التعليمية';
        $seoDescription = 'تصفّح مواد هذا الصف ومعلميه في بوابة المجد التعليمية: حصص شرح وبث مباشر ومتابعة مستمرة.';
    } elseif (str_starts_with($canonicalPath, 'teachers/')) {
        $teacherName = trim((string) data_get($page, 'props.teacher.name', ''));
        $seoTitle = ($teacherName !== '' ? $teacherName : 'ملف معلم').' | بوابة المجد التعليمية';
        $seoDescription = 'تعرّف على خبرة هذا المعلم ومواده وصفوفه في بوابة المجد التعليمية واحجز حصتك.';
    }
    $structuredData = [
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'EducationalOrganization',
                '@id' => $canonicalBase.'/#organization',
                'name' => 'بوابة المجد التعليمية',
                'url' => $canonicalBase.'/',
                'logo' => $ogImage,
                'description' => $metaDescription,
            ],
            [
                '@type' => 'WebSite',
                '@id' => $canonicalBase.'/#website',
                'name' => 'بوابة المجد التعليمية',
                'url' => $canonicalBase.'/',
                'inLanguage' => 'ar',
                'publisher' => ['@id' => $canonicalBase.'/#organization'],
            ],
            [
                '@type' => 'WebPage',
                '@id' => $canonicalUrl.'#webpage',
                'url' => $canonicalUrl,
                'name' => $seoTitle,
                'description' => $seoDescription,
                'inLanguage' => 'ar',
                'isPartOf' => ['@id' => $canonicalBase.'/#website'],
            ],
        ],
    ];
    // Auth/dashboard/checkout/error surfaces must never be indexed.
    // Allowlist: only the public marketing pages are indexable; every auth,
    // dashboard, checkout or utility surface is noindex by default.
    $indexablePaths = ['', 'teachers', 'grades', 'about', 'contact', 'our-apps', 'students-results'];
    $isNoIndex = ! in_array($canonicalPath, $indexablePaths, true)
        && ! str_starts_with($canonicalPath, 'grades/')
        && ! str_starts_with($canonicalPath, 'teachers/');
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl" data-site-theme="{{ $siteTheme }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="{{ $seoDescription }}">
        <meta name="google-site-verification" content="3iUCJ6nXrbwPJHgl_FsRVKqfG2KI3RRiPImLt8pCTfY">
                <meta name="theme-color" content="#05080f">
        <meta name="color-scheme" content="dark">
        @if ($isNoIndex)
            <meta name="robots" content="noindex, nofollow">
        @else
            <meta name="robots" content="index, follow, max-image-preview:large">
        @endif
        <link rel="alternate" hreflang="ar" href="{{ $canonicalUrl }}">
        <link rel="alternate" hreflang="x-default" href="{{ $canonicalUrl }}">
        <link rel="canonical" href="{{ $canonicalUrl }}">
        <!-- Open Graph / Twitter defaults; public pages may override via Inertia Head -->
        <meta property="og:site_name" content="{{ $appName }}">
        <meta property="og:type" content="website">
        <meta property="og:locale" content="ar_QA">
        <meta property="og:title" content="{{ $seoTitle }}">
        <meta property="og:description" content="{{ $seoDescription }}">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:image" content="{{ $ogImage }}">
        <meta property="og:image:width" content="512">
        <meta property="og:image:height" content="512">
        <meta property="og:image:type" content="image/png">
        <meta property="og:image:alt" content="بوابة المجد التعليمية">
        <meta name="twitter:card" content="summary">
        <meta name="twitter:title" content="{{ $seoTitle }}">
        <meta name="twitter:description" content="{{ $seoDescription }}">
        <meta name="twitter:image" content="{{ $ogImage }}">
        <!-- Favicon & Brand Icons -->
        <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
        <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/logo-icon-192.png') }}">
        <link rel="icon" type="image/svg+xml" href="{{ asset('images/logo.svg') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/logo-icon-192.png') }}">
        <!-- PWA: installable from the mobile browser (footer «حمّل كتطبيق») -->
        <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="بوابة المجد">

        <title inertia>{{ $seoTitle }}</title>
        <script type="application/ld+json" nonce="{{ $cspNonce }}">{!! json_encode($structuredData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>

        <!-- Unified Dark Mode Enforcer -->
        <script nonce="{{ $cspNonce }}">
            document.documentElement.classList.add('dark');
            localStorage.setItem('theme', 'dark');
        </script>

        <!-- Fonts: keep the Arabic and Latin families consistent across all layouts. -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800;900&family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">

        <!-- Scripts -->
        @routes(null, $cspNonce)
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased bg-surface-950 text-white">
        @inertia
    </body>
</html>
