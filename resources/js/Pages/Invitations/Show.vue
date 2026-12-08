<script setup>
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ state: String, token: String, email: String, tenant: String, role: String });

const form = useForm({ name: '', password: '', password_confirmation: '' });

const submit = () => form.post(route('invitations.accept', { token: props.token }));
</script>

<template>
    <GuestLayout :title="t('invitation.title')" :lead="state === 'invalid' ? undefined : t('invitation.intro', { tenant, role })">
        <Head :title="t('invitation.title')" />

        <p v-if="state === 'invalid'" class="text-sm text-ink">{{ t('invitation.invalid') }}</p>

        <p v-else-if="state === 'wrong_user'" role="alert" class="rounded-md border-s-4 border-error bg-error-tint p-3 text-sm text-error">{{ t('invitation.wrong_user', { email }) }}</p>

        <form v-else class="space-y-4" @submit.prevent="submit">
            <template v-if="state === 'register'">
                <FormField for="email" :label="t('auth.email')">
                    <TextInput id="email" type="email" class="block w-full" :model-value="email" disabled />
                </FormField>
                <FormField for="name" :label="t('auth.name')" :error="form.errors.name">
                    <TextInput id="name" class="block w-full" v-model="form.name" required autofocus autocomplete="name" />
                </FormField>
                <FormField for="password" :label="t('auth.password')" :error="form.errors.password">
                    <TextInput id="password" type="password" class="block w-full" v-model="form.password" required autocomplete="new-password" />
                </FormField>
                <FormField for="password_confirmation" :label="t('auth.password_confirmation')">
                    <TextInput id="password_confirmation" type="password" class="block w-full" v-model="form.password_confirmation" required autocomplete="new-password" />
                </FormField>
            </template>

            <PrimaryButton class="w-full" :disabled="form.processing">
                {{ state === 'register' ? t('invitation.create_account') : t('invitation.accept') }}
            </PrimaryButton>
        </form>
    </GuestLayout>
</template>
