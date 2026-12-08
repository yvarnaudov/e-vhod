<script setup>
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({
    email: { type: String, required: true },
    token: { type: String, required: true },
});

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.store'), { onFinish: () => form.reset('password', 'password_confirmation') });
};
</script>

<template>
    <GuestLayout :title="t('auth.reset_title')">
        <Head :title="t('auth.reset_title')" />

        <form class="space-y-4" @submit.prevent="submit">
            <FormField for="email" :label="t('auth.email')" :error="form.errors.email">
                <TextInput id="email" type="email" class="block w-full" v-model="form.email" required autocomplete="username" />
            </FormField>

            <FormField for="password" :label="t('auth.password_new')" :error="form.errors.password">
                <TextInput id="password" type="password" class="block w-full" v-model="form.password" required autofocus autocomplete="new-password" />
            </FormField>

            <FormField for="password_confirmation" :label="t('auth.password_confirmation')" :error="form.errors.password_confirmation">
                <TextInput id="password_confirmation" type="password" class="block w-full" v-model="form.password_confirmation" required autocomplete="new-password" />
            </FormField>

            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.reset_submit') }}</PrimaryButton>
        </form>
    </GuestLayout>
</template>
