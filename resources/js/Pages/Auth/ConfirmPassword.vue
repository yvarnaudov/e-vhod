<script setup>
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const form = useForm({ password: '' });

const submit = () => form.post(route('password.confirm'), { onFinish: () => form.reset() });
</script>

<template>
    <GuestLayout :title="t('auth.confirm_title')" :lead="t('auth.confirm_lead')">
        <Head :title="t('auth.confirm_title')" />

        <form class="space-y-4" @submit.prevent="submit">
            <FormField for="password" :label="t('auth.password')" :error="form.errors.password">
                <TextInput id="password" type="password" class="block w-full" v-model="form.password" required autofocus autocomplete="current-password" />
            </FormField>

            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.confirm_submit') }}</PrimaryButton>
        </form>
    </GuestLayout>
</template>
