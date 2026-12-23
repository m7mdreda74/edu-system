<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Replace only known placeholder claims; administrator content is preserved.
        $replacements = [
            'home_faqs' => [
                // Demo WhatsApp number -> the platform's real support number.
                '+974 5555 6666' => '+974 7015 9941',
                // No native mobile app exists; study happens in the browser.
                'يمكنك الدراسة عبر الموقع مباشرة من أي متصفح، أو تنزيل تطبيق المنصة المخصص للأجهزة الذكية (آيفون، آيباد، أندرويد، وهواوي) لضمان أفضل سرعة تشغيل للفيديوهات.'
                    => 'يمكنك الدراسة عبر الموقع مباشرة من أي متصفح على الجوال أو الآيباد أو الكمبيوتر.',
                // Stripe is not an enabled payment gateway.
                ' (Stripe)' => '',
                '(Stripe)' => '',
            ],
            'about_pillars' => [
                // Stray latin letter before the Arabic sentence.
                'nمنح الطالب' => 'منح الطالب',
            ],
        ];

        foreach ($replacements as $key => $map) {
            $value = DB::table('platform_settings')->where('key', $key)->value('value');

            if (! is_string($value) || $value === '') {
                continue;
            }

            $updated = str_replace(array_keys($map), array_values($map), $value);

            if ($updated !== $value) {
                DB::table('platform_settings')->where('key', $key)
                    ->update(['value' => $updated, 'updated_at' => now()]);
            }
        }

        Cache::forget('platform_settings');
    }

    public function down(): void
    {
        // Do not restore placeholder content or overwrite later changes.
    }
};
