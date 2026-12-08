<script setup>
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ status: String });

const form = useForm({ email: '' });

const submit = () => form.post(route('password.email'));
</script>

<template>
    <GuestLayout :title="t('auth.forgot_title')" :lead="t('auth.forgot_lead')">
        <Head :title="t('auth.forgot_title')" />

        <p v-if="status" role="status" class="mb-4 rounded-md border-s-4 border-success-ink bg-success-tint p-3 text-sm text-success-ink">{{ status }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <FormField for="email" :label="t('auth.email')" :error="form.errors.email">
                <TextInput id="email" type="email" class="block w-full" v-model="form.email" required autofocus autocomplete="username" />
            </FormField>

            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.forgot_send') }}</PrimaryButton>
        </form>

        <template #footer>
            <Link :href="route('login')" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.back_to_login') }}</Link>
        </template>
    </GuestLayout>
</template>
