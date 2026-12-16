<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    email: {
        type: String,
        required: true,
    },
    token: {
        type: String,
        required: true,
    },
});

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.store'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="إعادة تعيين كلمة المرور" />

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

            <div class="mt-4">
                <InputLabel for="password" value="كلمة المرور الجديدة" />

                <TextInput :error="form.errors.password"
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    minlength="8"
                    maxlength="255"
                    required
                    autocomplete="new-password"
                />

                <InputError for="password" class="mt-2" :message="form.errors.password" />
            </div>

            <div class="mt-4">
                <InputLabel
                    for="password_confirmation"
                    value="تأكيد كلمة المرور"
                />

                <TextInput :error="form.errors.password_confirmation"
                    id="password_confirmation"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password_confirmation"
                    minlength="8"
                    maxlength="255"
                    required
                    autocomplete="new-password"
                />

                <InputError for="password_confirmation"
                    class="mt-2"
                    :message="form.errors.password_confirmation"
                />
            </div>

            <div class="mt-4 flex items-center justify-end">
                <PrimaryButton
                    :class="{ 'opacity-25': form.processing }"
                    :disabled="form.processing"
                >
                    إعادة تعيين كلمة المرور
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
