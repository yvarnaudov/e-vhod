<script setup>
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import { t } from '@/i18n';

// The password was right; the code from the authenticator app (or, without the phone, a recovery code) completes the sign-in.
const recovery = ref(false);
const codeInput = ref(null);
const recoveryInput = ref(null);

const form = useForm({ code: '', recovery_code: '' });

const toggle = async () => {
    recovery.value = !recovery.value;
    form.clearErrors();
    form.reset();
    await nextTick();
    (recovery.value ? recoveryInput : codeInput).value?.focus();
};

const submit = () => form.transform((data) => (recovery.value ? { recovery_code: data.recovery_code } : { code: data.code })).post(route('two-factor.login'), { onFinish: () => form.reset() });
</script>

<template>
    <GuestLayout :title="t('two_factor.challenge_title')" :lead="recovery ? t('two_factor.challenge_recovery_lead') : t('two_factor.challenge_lead')">
        <Head :title="t('two_factor.challenge_title')" />

        <form class="space-y-4" @submit.prevent="submit">
            <FormField v-if="!recovery" for="code" :label="t('two_factor.code')" :error="form.errors.code">
                <TextInput id="code" ref="codeInput" v-model="form.code" class="block w-full font-mono tracking-widest" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus />
            </FormField>

            <FormField v-else for="recovery_code" :label="t('two_factor.recovery_code')" :error="form.errors.recovery_code">
                <TextInput id="recovery_code" ref="recoveryInput" v-model="form.recovery_code" class="block w-full font-mono tracking-wider" autocomplete="off" autocapitalize="characters" spellcheck="false" required />
            </FormField>

            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.login') }}</PrimaryButton>
        </form>

        <template #footer>
            <button type="button" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover" @click="toggle">
                {{ recovery ? t('two_factor.use_app') : t('two_factor.use_recovery') }}
            </button>
            <Link :href="route('login')" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.back_to_login') }}</Link>
        </template>
    </GuestLayout>
</template>
