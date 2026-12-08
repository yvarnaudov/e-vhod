<script setup>
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const form = useForm({
    organization_name: '',
    slug: '',
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    accept_terms: false,
});

const submit = () => {
    form.post(route('register'), { onFinish: () => form.reset('password', 'password_confirmation') });
};
</script>

<template>
    <GuestLayout :title="t('auth.register_title')" :lead="t('auth.register_lead')">
        <Head :title="t('auth.register_title')" />

        <form class="space-y-4" @submit.prevent="submit">
            <FormField for="organization_name" :label="t('auth.organization_name')" :hint="t('auth.organization_hint')" :error="form.errors.organization_name">
                <TextInput id="organization_name" type="text" class="block w-full" v-model="form.organization_name" required autofocus />
            </FormField>

            <FormField for="slug" :label="t('auth.slug')" :hint="t('auth.slug_hint')" :error="form.errors.slug">
                <TextInput id="slug" type="text" class="block w-full" v-model="form.slug" autocomplete="off" />
            </FormField>

            <FormField for="name" :label="t('auth.name')" :error="form.errors.name">
                <TextInput id="name" type="text" class="block w-full" v-model="form.name" required autocomplete="name" />
            </FormField>

            <FormField for="email" :label="t('auth.email')" :error="form.errors.email">
                <TextInput id="email" type="email" class="block w-full" v-model="form.email" required autocomplete="username" />
            </FormField>

            <FormField for="password" :label="t('auth.password')" :error="form.errors.password">
                <TextInput id="password" type="password" class="block w-full" v-model="form.password" required autocomplete="new-password" />
            </FormField>

            <FormField for="password_confirmation" :label="t('auth.password_confirmation')" :error="form.errors.password_confirmation">
                <TextInput id="password_confirmation" type="password" class="block w-full" v-model="form.password_confirmation" required autocomplete="new-password" />
            </FormField>

            <div>
                <label class="flex items-start gap-3 text-sm text-ink">
                    <input v-model="form.accept_terms" type="checkbox" required class="mt-0.5 size-5 shrink-0 rounded" />
                    <span>{{ t('auth.accept_terms_before') }} <a :href="route('privacy')" target="_blank" rel="noopener" class="font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.accept_terms_link') }}</a> {{ t('auth.accept_terms_after') }}</span>
                </label>
                <p v-if="form.errors.accept_terms" class="mt-1 text-sm text-error">{{ form.errors.accept_terms }}</p>
            </div>

            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.register') }}</PrimaryButton>
        </form>

        <template #footer>
            <span>{{ t('auth.have_account') }}</span>
            <Link :href="route('login')" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.login') }}</Link>
        </template>
    </GuestLayout>
</template>
