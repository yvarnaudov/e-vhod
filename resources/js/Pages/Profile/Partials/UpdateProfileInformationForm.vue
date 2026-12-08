<script setup>
import FormField from '@/Components/FormField.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ mustVerifyEmail: Boolean, status: String });

const user = usePage().props.auth.user;

const form = useForm({ name: user.name, email: user.email });
</script>

<template>
    <section>
        <p class="text-sm text-ink-2">{{ t('profile.info_lead') }}</p>

        <form class="mt-4 space-y-4" @submit.prevent="form.patch(route('profile.update'))">
            <FormField for="name" :label="t('auth.name')" :error="form.errors.name">
                <TextInput id="name" type="text" class="block w-full" v-model="form.name" required autocomplete="name" />
            </FormField>

            <FormField for="email" :label="t('auth.email')" :error="form.errors.email">
                <TextInput id="email" type="email" class="block w-full" v-model="form.email" required autocomplete="username" />
            </FormField>

            <div v-if="mustVerifyEmail && user.email_verified_at === null" class="text-sm text-ink">
                <p>{{ t('profile.unverified') }}</p>
                <Link :href="route('verification.send')" method="post" as="button" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('profile.resend') }}</Link>
                <p v-show="status === 'verification-link-sent'" role="status" class="mt-2 text-success-ink">{{ t('profile.link_sent') }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-4">
                <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                <p v-if="form.recentlySuccessful" role="status" class="text-sm text-success-ink">{{ t('profile.saved') }}</p>
            </div>
        </form>
    </section>
</template>
