<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

/*
 * «حمّل كتطبيق» — footer install entry point, mobile only.
 * All copy is formal Arabic (فصحى) at the owner's explicit request.
 * Responsive contract: full-width tap target on small phones, capped
 * width on larger phones, hidden from the md breakpoint up, and the
 * guidance sheet never overflows the viewport (dvh + scroll fallback).
 */

const deferredPrompt = ref(null);
const installed = ref(false);
const sheetOpen = ref(false);
const copied = ref(false);
let copyTimer = null;

const userAgent = computed(() => (typeof navigator !== 'undefined' ? navigator.userAgent || '' : ''));

const isStandalone = computed(() =>
    typeof window !== 'undefined'
    && (window.matchMedia?.('(display-mode: standalone)').matches
        || window.navigator.standalone === true),
);

const isInAppBrowser = computed(() =>
    /FBAN|FBAV|FB_IAB|Instagram|WhatsApp|Line\/|Twitter|Snapchat|TikTok|musical_ly|; wv\)/i.test(userAgent.value),
);

const isIos = computed(() =>
    /iPhone|iPad|iPod/i.test(userAgent.value)
    || (typeof navigator !== 'undefined'
        && navigator.platform === 'MacIntel'
        && navigator.maxTouchPoints > 1),
);

const showButton = computed(() => !installed.value && !isStandalone.value);

const sheetKind = computed(() => {
    if (isInAppBrowser.value) return 'in-app';
    if (isIos.value) return 'ios';
    return 'generic';
});

function capturePrompt(event) {
    event.preventDefault();
    deferredPrompt.value = event;
}

function onInstalled() {
    installed.value = true;
    deferredPrompt.value = null;
    sheetOpen.value = false;
}

onMounted(() => {
    if (typeof window === 'undefined') return;
    // app.js captures the event early (it can fire before this mounts).
    if (window.__almagdInstallPrompt) {
        deferredPrompt.value = window.__almagdInstallPrompt;
    }
    window.addEventListener('beforeinstallprompt', capturePrompt);
    window.addEventListener('appinstalled', onInstalled);
});

onBeforeUnmount(() => {
    if (typeof window === 'undefined') return;
    window.removeEventListener('beforeinstallprompt', capturePrompt);
    window.removeEventListener('appinstalled', onInstalled);
    if (copyTimer) window.clearTimeout(copyTimer);
});

async function onInstallClick() {
    const promptEvent = deferredPrompt.value || window.__almagdInstallPrompt;
    if (promptEvent && !isInAppBrowser.value) {
        try {
            await promptEvent.prompt();
            const choice = await promptEvent.userChoice;
            if (choice?.outcome === 'accepted') {
                installed.value = true;
            }
            deferredPrompt.value = null;
            window.__almagdInstallPrompt = null;
            return;
        } catch {
            // Fall through to the guidance sheet.
        }
    }
    sheetOpen.value = true;
}

function openInChrome() {
    const { host, pathname, search } = window.location;
    const fallback = encodeURIComponent(window.location.href);
    window.location.href =
        `intent://${host}${pathname}${search}#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=${fallback};end`;
}

async function copyLink() {
    const url = window.location.href;
    try {
        await navigator.clipboard.writeText(url);
    } catch {
        const textarea = document.createElement('textarea');
        textarea.value = url;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.select();
        document.execCommand('copy');
        document.body.removeChild(textarea);
    }
    copied.value = true;
    if (copyTimer) window.clearTimeout(copyTimer);
    copyTimer = window.setTimeout(() => { copied.value = false; }, 2500);
}
</script>

<template>
    <!-- Mobile only: hidden from the md breakpoint (768px) upward. -->
    <div v-if="showButton" class="md:hidden w-full max-w-full">
        <div class="flex w-full flex-col items-center gap-3 text-center">
            <button
                type="button"
                class="btn-primary btn-lg min-h-[52px] w-full max-w-sm gap-2.5 leading-snug shadow-xl shadow-accent-500/20 focus-visible:ring-2 focus-visible:ring-accent-300 focus-visible:ring-offset-2 focus-visible:ring-offset-surface-950"
                @click="onInstallClick"
            >
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5 shrink-0" aria-hidden="true">
                    <path d="M12 3v12" />
                    <path d="m7 11 5 5 5-5" />
                    <path d="M4 21h16" />
                </svg>
                <span class="min-w-0">حمّل كتطبيق</span>
            </button>
            <p class="w-full max-w-sm text-[13px] leading-6 text-surface-400">
                يُثبَّت من المتصفح ويظهر كأيقونة على شاشتك. ليس في متجر Google Play ولا App Store.
            </p>
        </div>

        <!-- Guidance sheet: in-app browsers, iOS, or no native prompt. -->
        <Teleport to="body">
            <div
                v-if="sheetOpen"
                class="modal-overlay fixed inset-0 z-[70] flex items-end justify-center p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:items-center sm:p-6 md:hidden"
                role="dialog"
                aria-modal="true"
                aria-label="تثبيت بوابة المجد كتطبيق"
            >
                <div class="absolute inset-0 bg-black/70 backdrop-blur-sm" @click="sheetOpen = false" />
                <div
                    class="relative flex max-h-[92dvh] w-full max-w-md flex-col overflow-y-auto rounded-3xl border border-accent-500/15 bg-surface-900 p-5 text-start text-white shadow-2xl sm:p-6"
                    dir="rtl"
                >
                    <div class="mb-4 flex items-center gap-3">
                        <img
                            src="/images/logo-icon-192.png"
                            alt=""
                            class="h-12 w-12 shrink-0 rounded-2xl object-contain"
                            width="48"
                            height="48"
                        />
                        <h3 class="min-w-0 text-lg font-extrabold leading-snug sm:text-xl">
                            بوابة المجد التعليمية
                        </h3>
                    </div>

                    <template v-if="sheetKind === 'in-app'">
                        <p class="text-[15px] leading-7 text-surface-300">
                            لقد فتحت الصفحة من داخل تطبيق آخر، والتثبيت يحتاج إلى المتصفح نفسه.
                        </p>
                        <div class="mt-4 space-y-3 text-[15px] leading-7 text-surface-300">
                            <p>
                                اضغط «افتح في Chrome» بالأسفل، ثم اضغط «حمّل كتطبيق» من هناك.
                            </p>
                            <p>
                                إن لم يفتح الزر، فانسخ الرابط، وافتح Chrome، والصقه في الأعلى.
                            </p>
                        </div>
                        <div class="mt-5 flex w-full flex-col gap-2.5">
                            <button
                                type="button"
                                class="btn-primary btn-lg min-h-[52px] w-full leading-snug focus-visible:ring-2 focus-visible:ring-accent-300"
                                @click="openInChrome"
                            >
                                افتح في Chrome
                            </button>
                            <button
                                type="button"
                                class="btn-outline btn-lg min-h-[52px] w-full leading-snug focus-visible:ring-2 focus-visible:ring-accent-300"
                                @click="copyLink"
                            >
                                {{ copied ? 'تم نسخ الرابط' : 'انسخ الرابط' }}
                            </button>
                            <button
                                type="button"
                                class="btn-ghost btn-lg min-h-[52px] w-full leading-snug focus-visible:ring-2 focus-visible:ring-accent-300"
                                @click="sheetOpen = false"
                            >
                                حسنًا
                            </button>
                        </div>
                    </template>

                    <template v-else-if="sheetKind === 'ios'">
                        <p class="text-[15px] leading-7 text-surface-300">
                            لتثبيت بوابة المجد على شاشتك، اتبع الخطوات الآتية في متصفح Safari:
                        </p>
                        <ol class="mt-4 list-decimal space-y-2.5 ps-5 text-[15px] leading-7 text-surface-300">
                            <li>اضغط زر المشاركة في أسفل المتصفح.</li>
                            <li>اختر «إضافة إلى الشاشة الرئيسية».</li>
                            <li>اضغط «إضافة»، وستظهر أيقونة المنصة على شاشتك.</li>
                        </ol>
                        <button
                            type="button"
                            class="btn-primary btn-lg mt-5 min-h-[52px] w-full leading-snug focus-visible:ring-2 focus-visible:ring-accent-300"
                            @click="sheetOpen = false"
                        >
                            حسنًا
                        </button>
                    </template>

                    <template v-else>
                        <p class="text-[15px] leading-7 text-surface-300">
                            لتثبيت بوابة المجد على شاشتك، افتح قائمة المتصفح، ثم اختر «تثبيت التطبيق» أو «إضافة إلى الشاشة الرئيسية».
                        </p>
                        <div class="mt-5 flex w-full flex-col gap-2.5">
                            <button
                                type="button"
                                class="btn-outline btn-lg min-h-[52px] w-full leading-snug focus-visible:ring-2 focus-visible:ring-accent-300"
                                @click="copyLink"
                            >
                                {{ copied ? 'تم نسخ الرابط' : 'انسخ الرابط' }}
                            </button>
                            <button
                                type="button"
                                class="btn-primary btn-lg min-h-[52px] w-full leading-snug focus-visible:ring-2 focus-visible:ring-accent-300"
                                @click="sheetOpen = false"
                            >
                                حسنًا
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </Teleport>
    </div>
</template>
