<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Concerns\GuardsProductionSeeding;

use App\Domain\Settings\Models\PlatformSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

/**
 * Platform settings the admin panel edits.
 *
 * These are updated rather than replaced — an admin may already have tuned the
 * page copy, and re-seeding demo data should not undo their work. Only the
 * operational keys the demo depends on are forced.
 */
class PlatformSettingsSeeder extends Seeder
{
    use GuardsProductionSeeding;

    public function run(): void
    {
        $this->guardProductionSeeding();
        // Vodafone Cash receiving numbers are real money destinations: they
        // are set per grade by the admin (المراحل الدراسية) and are never
        // invented by a seeder. Checkout stays blocked for a grade until
        // the admin enters the real number.

        // Forced: the demo will not behave correctly without these.
        $operational = [
            'commission_percent' => '20',
            'site_theme' => 'royal',
        ];

        foreach ($operational as $key => $value) {
            PlatformSetting::updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string']);
        }

        // Defaults: only filled in when the admin has not set them.
        $defaults = [
            'platform_name' => 'بوابة المجد التعليمية',
            'contact_email' => 'support@almagd.com',
            'whatsapp_url' => 'https://wa.me/97470159941',
            'contact_phone' => '+974 7015 9941',
            'footer_desc' => 'منصة تعليمية قطرية تربط الطالب بأفضل المعلمين — اختر صفك، شاهد طريقة الشرح، واحجز مع من يناسبك.',
            'home_hero_badge' => 'منصة التعليم الأولى في قطر',
            'home_hero_title' => 'تفوّق في دراستك',
            'home_hero_subtitle' => 'مع المعلم اللي يناسبك',
            'home_hero_desc' => 'اختر صفك، ثم المادة، ثم شاهد المعلمين وطريقة شرح كل واحد فيهم — واحجز مع اللي يناسبك.',
            'home_hero_btn1' => 'اختر صفك الآن',
            'home_hero_btn2' => 'إنشاء حساب مجاني',
        ];

        foreach ($defaults as $key => $value) {
            PlatformSetting::firstOrCreate(['key' => $key], ['value' => $value, 'type' => 'string']);
        }

        Cache::forget('platform_settings');
        Cache::forget('home.grades');
        Cache::forget('home.featured_teachers');
    }

}
