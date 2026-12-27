<script setup>
import { computed } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Icon from '@/Components/Icon.vue';
import { Link } from '@inertiajs/vue3';
import { safeUrl } from '@/lib/sanitizeHtml';

const page = usePage();
const settings = computed(() => page.props.settings || {});

const badge = computed(() => settings.value.app_badge || 'تطبيقات بوابة المجد للأجهزة الذكية');
const title = computed(() => settings.value.app_title || 'حمّل تطبيقات المنصة');
const desc = computed(() => settings.value.app_desc || 'لضمان تجربة تعليمية سلسة وخالية من الانقطاع وبث فيديوهات فائق السرعة، حمّل تطبيقات بوابة المجد التعليمية المخصصة لأجهزة الكمبيوتر والهواتف الذكية.');

const winUrl = computed(() => safeUrl(settings.value.app_win_url));
const macUrl = computed(() => safeUrl(settings.value.app_mac_url));
const iosUrl = computed(() => safeUrl(settings.value.app_ios_url));
const androidUrl = computed(() => safeUrl(settings.value.app_android_url));
const huaweiUrl = computed(() => safeUrl(settings.value.app_huawei_url));
const hasAnyAppUrl = computed(() => Boolean(winUrl.value || macUrl.value || iosUrl.value || androidUrl.value || huaweiUrl.value));
</script>

<template>
    <AppLayout>
        <Head title="تطبيقاتنا">
            <meta name="description" :content="desc" />
            <meta property="og:title" :content="`${title} — بوابة المجد التعليمية`" />
            <meta property="og:description" :content="desc" />
            <meta property="og:type" content="website" />
        </Head>

        <div class="bg-transparent py-16" dir="rtl">
            <div class="container-app px-4 max-w-4xl text-center">
                <!-- Header -->
                <div class="text-center mb-12">
                    <span class="badge bg-primary-50 text-primary-700 dark:bg-primary-950 dark:text-primary-300 mb-3 inline-block">{{ badge }}</span>
                    <h1 class="text-3xl md:text-4xl font-black text-surface-900 dark:text-white mb-4">{{ title }}</h1>
                    <p class="text-surface-500 dark:text-surface-400 text-sm leading-relaxed max-w-2xl mx-auto">
                        {{ desc }}
                    </p>
                </div>

                <!-- Apps Grid (hidden until real store links exist in settings) -->
                <div v-if="hasAnyAppUrl" class="grid grid-cols-1 md:grid-cols-2 gap-8 mb-12 text-start">
                    
                    <!-- Desktop Apps Card -->
                    <div class="card p-8 border border-surface-200 dark:border-surface-800 flex flex-col justify-between">
                        <div>
                            <div class="p-3 bg-primary-50 dark:bg-primary-950 text-primary-600 dark:text-primary-400 rounded-xl w-fit mb-4">
                                <Icon name="globe" class="w-7 h-7" />
                            </div>
                            <h3 class="text-lg font-black text-surface-900 dark:text-white mb-2">تطبيق الكمبيوتر واللابتوب</h3>
                            <p class="text-xs text-surface-500 dark:text-surface-400 leading-relaxed mb-6">
                                يوفر التطبيق أسرع استجابة لتشغيل الفيديوهات وحل الامتحانات والشيتات بملء الشاشة مع حماية الخصوصية ومكافحة برامج الغش وتسجيل الشاشة.
                            </p>
                        </div>
                        <div class="space-y-3">
                            <a v-if="winUrl" :href="winUrl" target="_blank" rel="noopener noreferrer" class="btn-primary w-full py-2.5 flex items-center justify-center gap-2 transition-transform duration-200 hover:scale-[1.02]">
                                <Icon name="globe" class="w-4 h-4 text-white" />
                                <span>تنزيل لنظام ويندوز (Windows App)</span>
                            </a>
                            <a v-if="macUrl" :href="macUrl" target="_blank" rel="noopener noreferrer" class="btn-outline w-full py-2.5 flex items-center justify-center gap-2 transition-transform duration-200 hover:scale-[1.02]">
                                <Icon name="globe" class="w-4 h-4" />
                                <span>تنزيل لنظام ماك (macOS App)</span>
                            </a>
                            <p v-if="!winUrl && !macUrl" class="text-xs text-surface-400 text-center py-2">روابط تطبيقات الكمبيوتر ستُضاف عند تجهيزها.</p>
                        </div>
                    </div>

                    <!-- Mobile Apps Card -->
                    <div class="card p-8 border border-surface-200 dark:border-surface-800 flex flex-col justify-between">
                        <div>
                            <div class="p-3 bg-accent-50 dark:bg-accent-950 text-accent-600 dark:text-accent-400 rounded-xl w-fit mb-4">
                                <Icon name="globe" class="w-7 h-7" />
                            </div>
                            <h3 class="text-lg font-black text-surface-900 dark:text-white mb-2">تطبيقات الهواتف الذكية والآيباد</h3>
                            <p class="text-xs text-surface-550 leading-relaxed mb-6">
                                تابع شروحات معلميك وحل تقييماتك وحصص الزووم التفاعلية أثناء التنقل بكل سهولة من جهاز الآيباد أو الهاتف الذكي.
                            </p>
                        </div>
                        <div class="grid grid-cols-1 gap-2.5">
                            <a v-if="iosUrl" :href="iosUrl" target="_blank" rel="noopener noreferrer" class="btn-outline w-full py-2 flex items-center justify-center gap-2 text-xs">
                                <Icon name="globe" class="w-4 h-4" />
                                <span>متوفر على Apple App Store</span>
                            </a>
                            <a v-if="androidUrl" :href="androidUrl" target="_blank" rel="noopener noreferrer" class="btn-outline w-full py-2 flex items-center justify-center gap-2 text-xs">
                                <Icon name="globe" class="w-4 h-4" />
                                <span>متوفر على Google Play Store</span>
                            </a>
                            <a v-if="huaweiUrl" :href="huaweiUrl" target="_blank" rel="noopener noreferrer" class="btn-outline w-full py-2 flex items-center justify-center gap-2 text-xs">
                                <Icon name="globe" class="w-4 h-4" />
                                <span>متوفر على Huawei AppGallery</span>
                            </a>
                            <p v-if="!iosUrl && !androidUrl && !huaweiUrl" class="text-xs text-surface-400 text-center py-2">روابط تطبيقات الهاتف ستُضاف عند تجهيزها.</p>
                        </div>
                    </div>

                </div>

                <div v-else class="card p-8 border border-surface-200 dark:border-surface-800 max-w-2xl mx-auto mb-12">
                    <h3 class="font-bold text-surface-900 dark:text-white text-base mb-2">التطبيقات قيد التجهيز</h3>
                    <p class="text-xs text-surface-500 dark:text-surface-400 leading-relaxed mb-5">روابط التحميل ستظهر هنا فور اعتماد التطبيقات على المتاجر. حتى ذلك الحين يمكنك استخدام المنصة كاملة من المتصفح على أي جهاز.</p>
                    <Link :href="route('home')" class="btn-primary btn-sm inline-flex">العودة إلى الرئيسية</Link>
                </div>

                <!-- Access Guide -->
                <div v-if="hasAnyAppUrl" class="card p-8 border border-surface-200 dark:border-surface-800 text-start max-w-2xl mx-auto">
                    <h3 class="font-bold text-surface-900 dark:text-white text-base mb-4 text-center">خطوات تسجيل الدخول في التطبيق</h3>
                    <div class="space-y-4 text-xs text-surface-550 leading-relaxed">
                        <div class="flex gap-3 items-start">
                            <div class="w-5 h-5 bg-primary-100 dark:bg-primary-950 text-primary-600 dark:text-primary-400 rounded-full font-bold flex items-center justify-center flex-shrink-0 text-[10px]">١</div>
                            <p>قم بتسجيل الدخول إلى حسابك على موقع بوابة المجد التعليمية من خلال المتصفح بشكل اعتيادي.</p>
                        </div>
                        <div class="flex gap-3 items-start">
                            <div class="w-5 h-5 bg-primary-100 dark:bg-primary-950 text-primary-600 dark:text-primary-400 rounded-full font-bold flex items-center justify-center flex-shrink-0 text-[10px]">٢</div>
                            <p>توجه إلى حسابك الشخصي (الملف التعريفي) لتوليد رمز الاستجابة السريعة (QR Code) أو رقم الوصول الحصري.</p>
                        </div>
                        <div class="flex gap-3 items-start">
                            <div class="w-5 h-5 bg-primary-100 dark:bg-primary-950 text-primary-600 dark:text-primary-400 rounded-full font-bold flex items-center justify-center flex-shrink-0 text-[10px]">٣</div>
                            <p>افتح التطبيق المنزّل على جهازك، واضغط على "تسجيل عبر الباركود"، ووجه كاميرا الهاتف نحو الشاشة ليتم الدخول فوراً وبأمان.</p>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </AppLayout>
</template>
