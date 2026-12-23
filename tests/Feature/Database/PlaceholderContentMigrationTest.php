<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('fixes known placeholder claims in home faqs and about pillars only', function (): void {
    $migration = require database_path('migrations/2026_12_23_000200_fix_placeholder_content.php');

    DB::table('platform_settings')->updateOrInsert(
        ['key' => 'home_faqs'],
        ['value' => json_encode([
            ['q' => 'دعم؟', 'a' => 'عبر الواتساب على الرقم +974 5555 6666'],
            ['q' => 'جوال؟', 'a' => 'يمكنك الدراسة عبر الموقع مباشرة من أي متصفح، أو تنزيل تطبيق المنصة المخصص للأجهزة الذكية (آيفون، آيباد، أندرويد، وهواوي) لضمان أفضل سرعة تشغيل للفيديوهات.'],
            ['q' => 'دفع؟', 'a' => 'الدفع عبر بطاقتك (Stripe).'],
            ['q' => 'مخصص؟', 'a' => 'محتوى كتبه الأدمن بنفسه.'],
        ], JSON_UNESCAPED_UNICODE)],
    );
    DB::table('platform_settings')->updateOrInsert(
        ['key' => 'about_pillars'],
        ['value' => json_encode([
            ['title' => 'التعليم المرن', 'desc' => 'nمنح الطالب كامل الحرية.', 'icon' => 'globe'],
        ], JSON_UNESCAPED_UNICODE)],
    );

    $migration->up();

    $faqs = (string) DB::table('platform_settings')->where('key', 'home_faqs')->value('value');
    $pillars = (string) DB::table('platform_settings')->where('key', 'about_pillars')->value('value');

    expect($faqs)->toContain('+974 7015 9941')
        ->and($faqs)->not->toContain('5555 6666')
        ->and($faqs)->not->toContain('تطبيق المنصة المخصص')
        ->and($faqs)->not->toContain('Stripe')
        ->and($faqs)->toContain('محتوى كتبه الأدمن بنفسه.')
        ->and($pillars)->toContain('منح الطالب')
        ->and($pillars)->not->toContain('nمنح');
});
