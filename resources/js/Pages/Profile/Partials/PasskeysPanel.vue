<script setup>
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { onMounted, ref, watch } from 'vue';
import { ask } from '@/confirm';
import { canCreatePasskey, createPasskey, postJson, signalAcceptedPasskeys, signalUnknownPasskey } from '@/passkeys';
import { fdate } from '@/money';
import { t } from '@/i18n';

// rp_id and user_handle come from the server: the Signal API must use exactly what the passkeys were made for.
const props = defineProps({ state: { type: Object, required: true }, impersonating: Boolean });

const supported = ref(null); // null while checking
const add = useForm({ password: '', name: '' });
const store = useForm({ credential: '', name: '' });
const busy = ref(false);

const errorFor = (err) => ({
    InvalidStateError: t('passkeys.error_exists'),
    SecurityError: t('passkeys.error_setup'),
}[err.name] ?? null); // NotAllowedError / AbortError: the user closed the dialog, nothing to say

const start = async () => {
    add.clearErrors();
    store.clearErrors();
    busy.value = true;
    try {
        const { ok, status, data } = await postJson(route('passkeys.options'), { password: add.password });
        if (!ok) {
            add.setError('password', status === 422 ? (data.errors?.password?.[0] ?? t('passkeys.error_generic')) : t('passkeys.error_generic'));
            return;
        }

        let credential;
        try {
            credential = await createPasskey(data);
        } catch (err) {
            const message = errorFor(err);
            if (message) add.setError('passkey', message);
            return;
        }

        const encoded = credential.toJSON();
        store.transform(() => ({ credential: JSON.stringify(encoded), name: add.name })).post(route('passkeys.store'), {
            preserveScroll: true,
            onSuccess: () => add.reset(),
            // Not kept by us: the password manager should not keep offering it either.
            onError: () => signalUnknownPasskey(data.rp?.id, encoded.id),
        });
    } finally {
        busy.value = false;
        add.reset('password');
    }
};

const renaming = ref(null);
const rename = useForm({ name: '' });
const startRename = (passkey) => {
    renaming.value = passkey.id;
    rename.name = passkey.name;
};
const saveRename = (passkey) => rename.put(route('passkeys.update', passkey.id), { preserveScroll: true, onSuccess: () => (renaming.value = null) });

const remove = useForm({});
const removePasskey = async (passkey) => {
    if (!(await ask(t('passkeys.remove_confirm', { name: passkey.name }), { danger: true, confirmLabel: t('passkeys.remove') }))) return;
    remove.delete(route('passkeys.destroy', passkey.id), { preserveScroll: true });
};

// The password manager learns which passkeys still count: on every visit and after every change of the list.
const sync = () => signalAcceptedPasskeys(props.state.rp_id, props.state.user_handle, props.state.list.map((p) => p.credential_id));
watch(() => props.state.list.map((p) => p.id).join(), sync);

onMounted(async () => {
    supported.value = await canCreatePasskey();
    sync();
});
</script>

<template>
    <section class="space-y-4">
        <p class="text-sm text-ink-2">{{ t('passkeys.lead') }}</p>

        <ul v-if="state.list.length" class="divide-y divide-rule rounded-md border border-rule">
            <li v-for="passkey in state.list" :key="passkey.id" class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center">
                <div class="min-w-0 flex-1">
                    <form v-if="renaming === passkey.id" class="flex flex-wrap items-start gap-2" @submit.prevent="saveRename(passkey)">
                        <TextInput :id="`pk-name-${passkey.id}`" v-model="rename.name" class="block w-full sm:w-72" maxlength="100" :aria-label="t('passkeys.name')" required />
                        <PrimaryButton :disabled="rename.processing">{{ t('common.save') }}</PrimaryButton>
                        <SecondaryButton @click="renaming = null">{{ t('common.cancel') }}</SecondaryButton>
                        <InputError class="w-full" :message="rename.errors.name" />
                    </form>
                    <template v-else>
                        <p class="flex flex-wrap items-center gap-2 font-medium text-ink">
                            {{ passkey.name }}
                            <StatusChip v-if="passkey.provider && passkey.provider !== passkey.name" tone="neutral">{{ passkey.provider }}</StatusChip>
                            <StatusChip v-if="passkey.synced" tone="success">{{ t('passkeys.synced') }}</StatusChip>
                        </p>
                        <p class="mt-0.5 text-sm text-ink-2">
                            {{ t('passkeys.added_on', { date: fdate(passkey.created_at.slice(0, 10)) }) }}
                            · {{ passkey.last_used_at ? t('passkeys.used_on', { date: fdate(passkey.last_used_at.slice(0, 10)) }) : t('passkeys.never_used') }}
                        </p>
                    </template>
                </div>
                <div v-if="!impersonating && renaming !== passkey.id" class="flex gap-2">
                    <SecondaryButton @click="startRename(passkey)">{{ t('passkeys.rename') }}</SecondaryButton>
                    <SecondaryButton danger :disabled="remove.processing" @click="removePasskey(passkey)">{{ t('passkeys.remove') }}</SecondaryButton>
                </div>
            </li>
        </ul>
        <p v-else class="text-sm text-ink-2">{{ t('passkeys.none') }}</p>

        <p v-if="impersonating" class="rounded-md bg-paper-3 p-3 text-sm text-ink-2">{{ t('passkeys.impersonating') }}</p>
        <p v-else-if="supported === false" class="rounded-md bg-paper-3 p-3 text-sm text-ink-2">{{ t('passkeys.unsupported') }}</p>
        <form v-else-if="supported" class="space-y-4 border-t border-rule pt-4" @submit.prevent="start">
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField for="pk-password" :label="t('auth.password')" :error="add.errors.password" :hint="t('passkeys.password_hint')">
                    <TextInput id="pk-password" v-model="add.password" type="password" class="block w-full" autocomplete="current-password" required />
                </FormField>
                <FormField for="pk-new-name" :label="t('passkeys.name_optional')" :hint="t('passkeys.name_hint')">
                    <TextInput id="pk-new-name" v-model="add.name" class="block w-full" maxlength="100" />
                </FormField>
            </div>
            <InputError :message="add.errors.passkey || store.errors.passkey" />
            <PrimaryButton :disabled="busy || store.processing">{{ t('passkeys.add') }}</PrimaryButton>
        </form>
    </section>
</template>
