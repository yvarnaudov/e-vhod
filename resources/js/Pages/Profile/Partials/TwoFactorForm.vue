<script setup>
import FormField from '@/Components/FormField.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

// The state comes from ProfileController: on/off, a setup waiting for its first code, the recovery codes left and who requires it.
const props = defineProps({ state: { type: Object, required: true }, recoveryCodes: { type: Array, default: null } });

const enable = useForm({ password: '' });
const confirm = useForm({ code: '' });
const manage = useForm({ password: '' });
const cancel = useForm({});

const start = () => enable.post(route('two-factor.enable'), { preserveScroll: true, onFinish: () => enable.reset() });
const submitCode = () => confirm.post(route('two-factor.confirm'), { preserveScroll: true, onSuccess: () => confirm.reset() });
const dropSetup = () => cancel.delete(route('two-factor.disable'), { preserveScroll: true });
const renew = () => manage.post(route('two-factor.recovery-codes'), { preserveScroll: true, onFinish: () => manage.reset() });
const switchOff = () => manage.delete(route('two-factor.disable'), { preserveScroll: true, onFinish: () => manage.reset() });

const required = computed(() => props.state.required_by ?? []);
const since = computed(() => fdate(props.state.confirmed_at?.slice(0, 10)));

const codesText = computed(() => (props.recoveryCodes ?? []).join('\n'));
const copied = ref(false);
const copyCodes = async () => {
    try {
        await navigator.clipboard.writeText(codesText.value);
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        // no clipboard (insecure page, old browser): the codes are on the screen and in the download
    }
};
const downloadCodes = () => {
    const url = URL.createObjectURL(new Blob([`${t('two_factor.codes_file_head')}\n\n${codesText.value}\n`], { type: 'text/plain;charset=utf-8' }));
    const a = Object.assign(document.createElement('a'), { href: url, download: 'evhod-rezervni-kodove.txt' });
    a.click();
    URL.revokeObjectURL(url);
};
</script>

<template>
    <section id="two-factor" class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <p class="text-sm text-ink-2">{{ t('two_factor.lead') }}</p>
            <StatusChip :tone="state.enabled ? 'success' : 'muted'">{{ state.enabled ? t('two_factor.on') : t('two_factor.off') }}</StatusChip>
        </div>

        <p v-if="required.length && !state.enabled" class="rounded-md border-s-4 border-warn-ink bg-warn-tint p-3 text-sm text-warn-ink" role="alert">
            {{ t('two_factor.required_by', { organizations: required.join(', ') }) }}
        </p>

        <p v-if="state.impersonating" class="rounded-md bg-paper-3 p-3 text-sm text-ink-2">{{ t('two_factor.impersonating') }}</p>

        <!-- Off: the password starts the setup. -->
        <form v-else-if="!state.enabled && !state.pending" class="space-y-4" @submit.prevent="start">
            <FormField for="tf-password" :label="t('auth.password')" :error="enable.errors.password" :hint="t('two_factor.password_hint')">
                <TextInput id="tf-password" v-model="enable.password" type="password" class="block w-full sm:w-80" autocomplete="current-password" required />
            </FormField>
            <PrimaryButton :disabled="enable.processing">{{ t('two_factor.enable') }}</PrimaryButton>
        </form>

        <!-- Setting up: scan, then prove it with a code. -->
        <div v-else-if="state.pending" class="grid gap-6 lg:grid-cols-[auto_1fr]">
            <div class="w-fit self-start rounded-md border border-rule bg-white p-2" role="img" :aria-label="t('two_factor.qr_label')" v-html="state.pending.qr" />
            <div class="space-y-4">
                <ol class="list-decimal space-y-2 ps-5 text-sm text-ink">
                    <li>{{ t('two_factor.step_app') }}</li>
                    <li>{{ t('two_factor.step_scan') }}</li>
                    <li>{{ t('two_factor.step_code') }}</li>
                </ol>
                <div>
                    <p class="text-sm text-ink-2">{{ t('two_factor.manual') }}</p>
                    <p class="mt-1 break-all font-mono text-base tracking-wider text-ink select-all">{{ state.pending.secret }}</p>
                </div>
                <form class="space-y-4" @submit.prevent="submitCode">
                    <FormField for="tf-code" :label="t('two_factor.code')" :error="confirm.errors.code">
                        <TextInput id="tf-code" v-model="confirm.code" class="block w-full font-mono tracking-widest sm:w-48" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required />
                    </FormField>
                    <div class="flex flex-wrap gap-3">
                        <PrimaryButton :disabled="confirm.processing">{{ t('two_factor.confirm') }}</PrimaryButton>
                        <SecondaryButton :disabled="cancel.processing" @click="dropSetup">{{ t('common.cancel') }}</SecondaryButton>
                    </div>
                </form>
            </div>
        </div>

        <!-- On. -->
        <template v-else>
            <p class="text-sm text-ink">
                {{ t('two_factor.since', { date: since }) }}
                <span :class="state.codes_left <= 2 ? 'font-medium text-warn-ink' : 'text-ink-2'">{{ t('two_factor.codes_left', { count: state.codes_left }) }}</span>
            </p>

            <div v-if="recoveryCodes?.length" class="rounded-md border-s-4 border-warn-ink bg-warn-tint p-4">
                <p class="text-sm font-medium text-warn-ink">{{ t('two_factor.codes_title') }}</p>
                <p class="mt-1 text-sm text-warn-ink">{{ t('two_factor.codes_lead') }}</p>
                <ul class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 font-mono text-base text-ink sm:w-fit">
                    <li v-for="code in recoveryCodes" :key="code" class="select-all">{{ code }}</li>
                </ul>
                <div class="mt-3 flex flex-wrap gap-3">
                    <SecondaryButton @click="copyCodes">{{ copied ? t('two_factor.copied') : t('two_factor.copy') }}</SecondaryButton>
                    <SecondaryButton @click="downloadCodes">{{ t('two_factor.download') }}</SecondaryButton>
                </div>
            </div>

            <form class="space-y-4" @submit.prevent="renew">
                <p v-if="required.length" class="text-sm text-ink-2">{{ t('two_factor.off_warning', { organizations: required.join(', ') }) }}</p>
                <FormField for="tf-manage-password" :label="t('auth.password')" :error="manage.errors.password" :hint="t('two_factor.manage_hint')">
                    <TextInput id="tf-manage-password" v-model="manage.password" type="password" class="block w-full sm:w-80" autocomplete="current-password" />
                </FormField>
                <div class="flex flex-wrap gap-3">
                    <SecondaryButton type="submit" :disabled="manage.processing">{{ t('two_factor.renew_codes') }}</SecondaryButton>
                    <SecondaryButton danger :disabled="manage.processing" @click="switchOff">{{ t('two_factor.disable') }}</SecondaryButton>
                </div>
            </form>
        </template>
    </section>
</template>
