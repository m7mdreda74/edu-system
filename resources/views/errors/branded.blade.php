{{-- Branded Arabic error page for non-Inertia requests (direct visits,
     crawlers, expired links). Self-contained: no Vite assets required. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} | بوابة المجد التعليمية</title>
    <link rel="icon" type="image/png" sizes="192x192" href="/images/logo-icon-192.png">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            background: #05080f; color: #fff; padding: 1rem;
            font-family: "Segoe UI", Tahoma, Arial, sans-serif; text-align: center;
        }
        .card { max-width: 28rem; }
        .logo { width: 5rem; height: 5rem; object-fit: contain; }
        .code { font-size: 6rem; font-weight: 900; line-height: 1; color: rgba(255,255,255,.12); margin: .5rem 0; }
        h1 { font-size: 1.6rem; margin: 0 0 .75rem; }
        p { color: rgba(255,255,255,.72); line-height: 1.9; margin: 0 0 1.75rem; }
        .actions { display: flex; gap: .75rem; justify-content: center; flex-wrap: wrap; }
        a.btn {
            display: inline-block; padding: .7rem 1.6rem; border-radius: .9rem; font-weight: 800;
            text-decoration: none; background: linear-gradient(135deg, #d4af37, #b8912a); color: #111827;
        }
        a.ghost { background: rgba(255,255,255,.08); color: #fff; border: 1px solid rgba(255,255,255,.25); }
        nav { margin-top: 1.75rem; display: flex; gap: 1.25rem; justify-content: center; flex-wrap: wrap; font-size: .9rem; font-weight: 700; }
        nav a { color: #f3d27a; text-decoration: none; }
        nav a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <main class="card">
        <img class="logo" src="/images/logo-icon-192.png" alt="بوابة المجد التعليمية" width="192" height="192">
        <div class="code">{{ $status }}</div>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
        <div class="actions">
            <a class="btn" href="/">العودة للرئيسية</a>
            <a class="btn ghost" href="/grades">تصفح الصفوف</a>
        </div>
        <nav aria-label="روابط مساعدة">
            <a href="/teachers">المعلمون</a>
            <a href="/login">تسجيل الدخول</a>
            <a href="/contact">تواصل معنا</a>
        </nav>
    </main>
</body>
</html>
