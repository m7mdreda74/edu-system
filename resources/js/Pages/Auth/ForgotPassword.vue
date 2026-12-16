<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';

defineProps({
    status: {
        type: String,
    },
});

const form = useForm({
    email: '',
});

const submit = () => {
    form.post(route('password.email'));
};
</script>

<template>
    <GuestLayout>
        <Head title="نسيت كلمة المرور" />

        <div class="mb-4 text-sm text-surface-600 dark:text-surface-300">
            هل نسيت كلمة المرور؟ لا مشكلة. اكتب بريدك الإلكتروني وسنرسل لك
            رابطًا لإعادة تعيين كلمة المرور.
        </div>

        <div
            v-if="status"
            class="mb-4 text-sm font-medium text-green-600"
        >
            {{ status }}
        </div>

        <form @submit.prevent="submit">
            <div>
                <InputLabel for="email" value="البريد الإلكتروني" />

                <TextInput :error="form.errors.email"
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    maxlength="255"
                    required
                    autofocus
                    autocomplete="username"
                />

                <InputError for="email" class="mt-2" :message="form.errors.email" />
            </div>

            <div class="mt-4 flex items-center justify-end">
                <PrimaryButton
                    :class="{ 'opacity-25': form.processing }"
                    :disabled="form.processing"
                >
                    إرسال رابط إعادة التعيين
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
