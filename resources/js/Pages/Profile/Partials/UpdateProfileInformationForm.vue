<script setup>
import { ref } from 'vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useClearErrorsOnInput } from '@/composables/useClearErrorsOnInput';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const user = usePage().props.auth.user;
const isTeacher = (user.roles ?? []).includes('teacher');
const emailPrefix = ref((user.email ?? '').split('@')[0]);

const form = useForm({
    name: user.name,
    email: user.email,
    // Teachers never send this — their photo is public-facing and set by an
    // admin, and the server rejects the field for them outright.
    ...(isTeacher ? {} : { avatar: null }),
    // Teacher-only public profile fields; the server ignores them otherwise.
    headline: user.headline ?? '',
    bio: user.bio ?? '',
    intro_video_url: user.intro_video_url ?? '',
    intro_video_thumbnail: user.intro_video_thumbnail ?? '',
    years_experience: user.years_experience ?? null,
    _method: 'PATCH',
});

useClearErrorsOnInput(form);

function submit() {
    form.email = `${String(emailPrefix.value ?? '').trim().toLowerCase()}@almagd.com`;
    form.post(route('profile.update'), { forceFormData: true });
}
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-bold text-surface-900 dark:text-white">
                معلومات الحساب
            </h2>

            <p class="mt-1 text-sm text-surface-500 dark:text-surface-400">
                {{ isTeacher
                    ? 'تحديث بياناتك وملفك العام الذي يراه الطلاب قبل اختيار إحدى مجموعاتك أو حصصك الخاصة.'
                    : 'تحديث معلومات حسابك الشخصي والبريد الإلكتروني والصورة الشخصية.' }}
            </p>
        </header>

        <form
            @submit.prevent="submit"
            class="mt-6 space-y-6"
        >
            <!-- Avatar — read-only for teachers, whose photo the platform owns -->
            <div>
                <InputLabel value="الصورة الشخصية" />
                <div class="mt-2 flex items-center gap-4">
                    <img loading="lazy" decoding="async" v-if="user.avatar" :src="user.avatar" :alt="user.name" class="w-16 h-16 rounded-full object-cover border" />
                    <div v-else class="w-16 h-16 rounded-full bg-primary-100 dark:bg-primary-900 flex items-center justify-center text-primary-700 font-bold border">
                        {{ user.name.charAt(0) }}
                    </div>

                    <p v-if="isTeacher" class="text-xs text-surface-500 dark:text-surface-400 leading-relaxed max-w-sm">
                        صورتك تظهر للطلاب في صفحات التصفح، ولذلك تتولى إدارة المنصة تحديثها.
                        للتغيير، تواصل مع الإدارة.
                    </p>

                    <input
                        v-else
                        id="avatar"
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        class="text-sm text-surface-500 file:mr-4 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-primary-50 file:text-primary-700 hover:file:bg-primary-100"
                        @input="form.avatar = $event.target.files[0]"
                    />
                </div>
                <InputError for="avatar" v-if="!isTeacher" class="mt-2" :message="form.errors.avatar" />
            </div>

            <div>
                <InputLabel for="name" value="الاسم" />

                <TextInput :error="form.errors.name"
                    id="name"
                    type="text"
                    class="mt-1 block w-full"
                    v-model="form.name"
                    maxlength="255"
                    required
                    autofocus
                    autocomplete="name"
                />

                <InputError for="name" class="mt-2" :message="form.errors.name" />
            </div>

            <div>
                <InputLabel for="email" value="البريد الإلكتروني" />

                <div dir="ltr" class="mt-1 flex items-center overflow-hidden rounded-md border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900">
                    <input
                        id="email"
                        v-model="emailPrefix"
                        type="text"
                        maxlength="240"
                        class="min-w-0 flex-1 border-0 bg-transparent px-3 py-2 text-sm text-gray-900 outline-none focus:ring-0 dark:text-gray-100"
                        placeholder="username"
                        required
                        autocomplete="username"
                    />
                    <span class="shrink-0 px-3 text-sm font-semibold text-primary-700 dark:text-primary-300">@almagd.com</span>
                </div>
                <p class="mt-1 text-xs text-surface-500 dark:text-surface-400">نطاق البريد ثابت لحسابات المنصة.</p>

                <InputError for="email" class="mt-2" :message="form.errors.email" />
            </div>

            <!-- ── Teacher public profile ─────────────────────────── -->
            <template v-if="isTeacher">
                <div class="pt-6 border-t border-surface-200 dark:border-surface-700">
                    <h3 class="font-bold text-surface-900 dark:text-white text-sm mb-1">ملفك العام للطلاب</h3>
                    <p class="text-xs text-surface-500 dark:text-surface-400">
                        الطالب يشوف الفيديو التعريفي ونبذتك قبل ما يختار إحدى مجموعاتك أو حصصك الخاصة — كمّلهم عشان تظهر بشكل أفضل.
                    </p>
                </div>

                <div>
                    <InputLabel for="headline" value="العنوان المختصر" />
                    <TextInput :error="form.errors.headline"
                        id="headline"
                        type="text"
                        class="mt-1 block w-full"
                        v-model="form.headline"
                        maxlength="255"
                        placeholder="معلم رياضيات — 12 سنة خبرة"
                    />
                    <InputError for="headline" class="mt-2" :message="form.errors.headline" />
                </div>

                <div>
                    <InputLabel for="bio" value="نبذة تعريفية" />
                    <textarea
                        id="bio"
                        v-model="form.bio"
                        rows="4"
                        maxlength="2000"
                        class="input mt-1 block w-full"
                        placeholder="اكتب عن أسلوبك في الشرح وخبرتك مع المنهج."
                    ></textarea>
                    <InputError for="bio" class="mt-2" :message="form.errors.bio" />
                </div>

                <div>
                    <InputLabel for="intro_video_url" value="رابط الفيديو التعريفي" />
                    <TextInput :error="form.errors.intro_video_url"
                        id="intro_video_url"
                        type="url"
                        dir="ltr"
                        class="mt-1 block w-full"
                        v-model="form.intro_video_url"
                        maxlength="2048"
                        placeholder="https://www.youtube.com/watch?v=..."
                    />
                    <p class="text-xs text-surface-400 mt-1">يدعم روابط يوتيوب وفيميو.</p>
                    <InputError for="intro_video_url" class="mt-2" :message="form.errors.intro_video_url" />
                </div>

                <div>
                    <InputLabel for="intro_video_thumbnail" value="صورة مصغّرة للفيديو" />
                    <TextInput :error="form.errors.intro_video_thumbnail"
                        id="intro_video_thumbnail"
                        type="url"
                        dir="ltr"
                        class="mt-1 block w-full"
                        v-model="form.intro_video_thumbnail"
                        maxlength="2048"
                        placeholder="https://..."
                    />
                    <InputError for="intro_video_thumbnail" class="mt-2" :message="form.errors.intro_video_thumbnail" />
                </div>

                <div>
                    <InputLabel for="years_experience" value="سنوات الخبرة" />
                    <TextInput :error="form.errors.years_experience"
                        id="years_experience"
                        type="number"
                        min="0"
                        max="70"
                        class="mt-1 block w-full"
                        v-model="form.years_experience"
                    />
                    <InputError for="years_experience" class="mt-2" :message="form.errors.years_experience" />
                </div>
            </template>

            <div v-if="mustVerifyEmail && user.email_verified_at === null">
                <p class="mt-2 text-sm text-gray-800">
                    بريدك الإلكتروني غير مُفعّل.
                    <Link
                        :href="route('verification.send')"
                        method="post"
                        as="button"
                        class="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                    >
                        اضغط هنا لإعادة إرسال رسالة التفعيل.
                    </Link>
                </p>

                <div
                    v-show="status === 'verification-link-sent'"
                    class="mt-2 text-sm font-medium text-green-600"
                >
                    تم إرسال رابط تفعيل جديد إلى بريدك الإلكتروني.
                </div>
            </div>

            <div class="flex items-center gap-4">
                <PrimaryButton :disabled="form.processing">حفظ</PrimaryButton>

                <Transition
                    enter-active-class="transition ease-in-out"
                    enter-from-class="opacity-0"
                    leave-active-class="transition ease-in-out"
                    leave-to-class="opacity-0"
                >
                    <p
                        v-if="form.recentlySuccessful"
                        class="text-sm text-gray-600"
                    >
                        تم الحفظ.
                    </p>
                </Transition>
            </div>
        </form>
    </section>
</template>
