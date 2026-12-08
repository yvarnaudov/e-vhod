<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import FormField from '@/Components/FormField.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { canAutofillPasskey, getPasskey, postJson, signalUnknownPasskey, webauthnAvailable } from '@/passkeys';
import { t } from '@/i18n';

defineProps({ canResetPassword: Boolean, status: String });

const form = useForm({ email: '', password: '', remember: false });

const submit = () => {
    form.post(route('login'), { onFinish: () => form.reset('password') });
};

// --- passkeys: the browser's suggestion in the e-mail field (conditional mediation) and an explicit button ----------------
const passkeys = ref(false);
const passkeyForm = useForm({ credential: '', remember: false });
let autofill = new AbortController();

const verify = (credential, rpId) => {
    const encoded = credential.toJSON();
    passkeyForm
        .transform(() => ({ credential: JSON.stringify(encoded), remember: form.remember }))
        .post(route('passkeys.login'), {
            onError: (errors) => {
                // A passkey this site does not know: the password manager is told to forget it; the suggestion is offered again.
                if (errors.passkey_unknown) signalUnknownPasskey(rpId, encoded.id);
                armAutofill();
            },
        });
};

const armAutofill = async () => {
    if (!(await canAutofillPasskey())) return;
    autofill.abort();
    autofill = new AbortController();
    const signal = autofill.signal;

    const { ok, data } = await postJson(route('passkeys.login-options'));
    if (!ok || signal.aborted) return;

    try {
        const credential = await getPasskey(data, { conditional: true, signal });
        if (credential) verify(credential, data.rpId);
    } catch (err) {
        if (!['NotAllowedError', 'AbortError'].includes(err.name)) console.warn('passkey autofill:', err);
    }
};

const withPasskey = async () => {
    autofill.abort(); // the open suggestion and a second dialog would collide
    autofill = new AbortController();
    passkeyForm.clearErrors();

    const { ok, data } = await postJson(route('passkeys.login-options'));
    if (!ok) {
        passkeyForm.setError('passkey', t('passkeys.error_generic'));
        return;
    }

    let credential;
    try {
        credential = await getPasskey(data, { signal: autofill.signal });
    } catch (err) {
        if (err.name === 'SecurityError') passkeyForm.setError('passkey', t('passkeys.error_setup'));
        armAutofill(); // cancelled: the suggestion comes back
        return;
    }
    verify(credential, data.rpId);
};

onMounted(async () => {
    passkeys.value = await webauthnAvailable();
    armAutofill();
});
onBeforeUnmount(() => autofill.abort());
</script>

<template>
    <GuestLayout :title="t('auth.login')" :lead="t('auth.login_lead')">
        <Head :title="t('auth.login')" />

        <p v-if="status" role="status" class="mb-4 rounded-md border-s-4 border-success-ink bg-success-tint p-3 text-sm text-success-ink">{{ status }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <FormField for="email" :label="t('auth.email')" :error="form.errors.email">
                <TextInput id="email" type="email" class="block w-full" v-model="form.email" required autofocus aria-describedby="guest-title guest-lead" autocomplete="username webauthn" />
            </FormField>

            <FormField for="password" :label="t('auth.password')" :error="form.errors.password">
                <TextInput id="password" type="password" class="block w-full" v-model="form.password" required autocomplete="current-password" />
            </FormField>

            <label class="flex min-h-11 items-center gap-3 text-sm text-ink">
                <Checkbox name="remember" v-model:checked="form.remember" />
                {{ t('auth.remember') }}
            </label>

            <PrimaryButton class="w-full" :disabled="form.processing">{{ t('auth.login') }}</PrimaryButton>
        </form>

        <div v-if="passkeys" class="mt-4 border-t border-rule pt-4">
            <SecondaryButton class="w-full" :disabled="passkeyForm.processing" @click="withPasskey">{{ t('passkeys.sign_in') }}</SecondaryButton>
            <InputError class="mt-2" :message="passkeyForm.errors.passkey" />
        </div>

        <template #footer>
            <Link v-if="canResetPassword" :href="route('password.request')" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.forgot') }}</Link>
            <Link :href="route('register')" class="inline-flex min-h-11 items-center font-medium text-link underline underline-offset-2 hover:text-primary-hover">{{ t('auth.register') }}</Link>
        </template>
    </GuestLayout>
</template>
