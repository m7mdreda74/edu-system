<script setup>
import { nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { createAdminPasswordGate, isAdminMutationVisit } from '@/lib/adminPasswordGate';

// Sensitive admin operations need a recent password confirmation. Instead
// of letting the operation bounce to the confirm-password page (which lost
// the original request and forced the admin to repeat it), hold the visit,
// confirm in this modal, then replay the operation once automatically.
const page = usePage();
const show = ref(false);
const password = ref('');
const error = ref('');
const processing = ref(false);
const inputRef = ref(null);

const gate = createAdminPasswordGate({
    visit: (url, options) => router.visit(url, options),
    confirmPassword: async (value) => {
        const { data } = await axios.post(route('password.confirm'), { password: value }, {
            headers: { Accept: 'application/json' },
        });
        return data;
    },
    onPrompt: () => {
        error.value = '';
        password.value = '';
        show.value = true;
        nextTick(() => inputRef.value?.focus());
    },
    onClose: () => {
        show.value = false;
        password.value = '';
        error.value = '';
    },
});

watch(
    () => page.props.auth?.password_confirmation,
    (state) => gate.sync(state),
    { immediate: true, deep: true },
);

let removeBeforeListener;
let removeInvalidListener;
let axiosInterceptorId;

onMounted(() => {
    // Admin screens that save via axios (settings, site pages) get a 423
    // instead of a redirect; hold and replay them the same way.
    axiosInterceptorId = axios.interceptors.response.use(
        (response) => response,
        (error) => {
            const config = error.config;
            if (
                error.response?.status === 423
                && config
                && !config.__passwordRetried
                && isAdminMutationVisit({ method: config.method, url: config.url })
            ) {
                return gate.holdAction(() => axios({ ...config, __passwordRetried: true }));
            }
            return Promise.reject(error);
        },
    );
    removeBeforeListener = router.on('before', (event) => {
        if (!gate.handleBefore(event.detail.visit)) {
            event.preventDefault();
        }
    });
    removeInvalidListener = router.on('invalid', (event) => {
        if (gate.handleInvalid(event.detail.response)) {
            event.preventDefault();
        }
    });
});

onUnmounted(() => {
    removeBeforeListener?.();
    removeInvalidListener?.();
    if (axiosInterceptorId !== undefined) {
        axios.interceptors.response.eject(axiosInterceptorId);
    }
});

async function submit() {
    if (processing.value || !password.value) return;
    processing.value = true;
    error.value = '';

    try {
        await gate.confirm(password.value);
    } catch (e) {
        error.value = e.response?.data?.errors?.password?.[0]
            ?? e.response?.data?.message
            ?? 'كلمة المرور غير صحيحة.';
        password.value = '';
        nextTick(() => inputRef.value?.focus());
    } finally {
        processing.value = false;
    }
}

function cancel() {
    if (processing.value) return;
    gate.cancel();
}
</script>

<template>
    <Teleport to="body">
        <div
            v-if="show"
            class="modal-overlay fixed inset-0 z-[9999] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4"
            dir="rtl"
            @click.self="cancel"
            @keydown.escape="cancel"
        >
            <form
                class="w-full max-w-md rounded-2xl bg-surface-900 border border-surface-700 p-6 shadow-2xl"
                @submit.prevent="submit"
            >
                <h2 class="text-lg font-bold text-white">تأكيد كلمة المرور</h2>
                <p class="mt-2 text-sm text-surface-300">
                    هذا إجراء إداري حساس. أكّد كلمة المرور وسيتم تنفيذ العملية مباشرة من غير ما تعيدها.
                </p>

                <label class="mt-5 block text-sm font-bold text-surface-200" for="admin-confirm-password">
                    كلمة المرور
                </label>
                <input
                    id="admin-confirm-password"
                    ref="inputRef"
                    v-model="password"
                    type="password"
                    class="mt-2 w-full rounded-xl border border-surface-600 bg-surface-950 px-4 py-3 text-white outline-none focus:border-primary-500"
                    autocomplete="current-password"
                    maxlength="255"
                    required
                />
                <p v-if="error" class="mt-2 text-sm font-bold text-red-400">{{ error }}</p>

                <div class="mt-6 flex items-center justify-end gap-3">
                    <button
                        type="button"
                        class="rounded-xl border border-surface-600 px-5 py-2.5 text-sm font-bold text-surface-200 hover:bg-surface-800 disabled:opacity-50"
                        :disabled="processing"
                        @click="cancel"
                    >
                        إلغاء
                    </button>
                    <button
                        type="submit"
                        class="rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-primary-700 disabled:opacity-50"
                        :disabled="processing || !password"
                    >
                        {{ processing ? 'جارٍ التأكيد…' : 'تأكيد وتنفيذ' }}
                    </button>
                </div>
            </form>
        </div>
    </Teleport>
</template>
