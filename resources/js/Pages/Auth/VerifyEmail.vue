<script setup>
import { computed } from 'vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ status: String });

const form = useForm({});

const submit = () => form.post(route('verification.send'));

const verificationLinkSent = computed(() => props.status === 'verification-link-sent');
</script>

<template>
    <GuestLayout :title="t('auth.verify_title')" :lead="t('auth.verify_lead')">
        <Head :title="t('auth.verify_title')" />

        <p v-if="verificationLinkSent" role="status" class="mb-4 rounded-md border-s-4 border-success-ink bg-success-tint p-3 text-sm text-success-ink">{{ t('auth.verify_sent') }}</p>

        <form @submit.prevent="submit">
            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.verify_resend') }}</PrimaryButton>
        </form>

        <template #footer>
            <Link :href="route('logout')" method="post" as="button" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.logout') }}</Link>
        </template>
    </GuestLayout>
</template>
