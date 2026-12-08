<script setup>
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormActions from '@/Components/FormActions.vue';
import FormField from '@/Components/FormField.vue';
import Numbers from '@/Components/Epay/Numbers.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import Payout from '@/Components/Epay/Payout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TextInput from '@/Components/TextInput.vue';
import Unmatched from '@/Components/Epay/Unmatched.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({
    building: Object, merchant: Object, stage: String, notification_url: String, email: Object, bank_accounts: Array, numbers: Array, units: Array,
    unmatched: Array, in_transit: Array, transfers: Array, settlements: Array, currency: String, can: Object, self_test: Object,
});

const errors = () => usePage().props.errors;

const form = useForm({
    merchant_id: props.merchant?.merchant_id ?? '',
    display_name: props.merchant?.display_name ?? '',
    secret: '',
    bank_account_id: props.merchant?.bank_account_id ?? props.bank_accounts?.[0]?.id ?? '',
    active: props.merchant?.active ?? false,
});
useLeaveGuard(form);
const submit = () => form.put(route('tenant.epay.update'), { preserveScroll: true, onSuccess: () => form.reset('secret') });

// The five steps, each done, current or still ahead, from what the system knows.
const steps = computed(() => {
    const at = { contract: 0, activation: 2, live: 4 }[props.stage] ?? 0;
    return ['contract', 'credentials', 'address', 'activate', 'hand_out'].map((key, i) => ({ key, state: props.stage === 'live' && i === 4 ? 'current' : i < at ? 'done' : i === at ? 'current' : 'todo' }));
});
const stageTone = { contract: 'neutral', activation: 'warn', live: 'success' };

const mailto = computed(() => props.email ? `mailto:${props.email.to}?subject=${encodeURIComponent(props.email.subject)}&body=${encodeURIComponent(props.email.body)}` : '');
const copied = ref('');
const copy = async (key, text) => {
    try { await navigator.clipboard.writeText(text); copied.value = key; setTimeout(() => (copied.value = ''), 1500); } catch { /* no clipboard: the text is on screen */ }
};
const checkbox = 'size-5 rounded';

const testing = ref(false);
const testUnit = ref('');
const runTest = () => router.post(route('tenant.epay.self_test'), { unit_id: testUnit.value || null }, { preserveScroll: true, onStart: () => (testing.value = true), onFinish: () => (testing.value = false) });
</script>

<template>
    <Head :title="t('epay.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('epay.title') }}
                <StatusChip v-if="building" :tone="stageTone[stage]">{{ t('epay.stage_' + stage) }}</StatusChip>
                <template v-if="building" #meta><span>{{ building.name }}</span></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!building" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('epay.no_building') }}</p>

            <template v-else>
                <Panel :title="t('epay.how_title')" class="print:hidden">
                    <p class="-mt-1 mb-4 text-sm text-ink-2">{{ t('epay.how_text') }}</p>
                    <ol class="grid gap-3 lg:grid-cols-5">
                        <li v-for="(s, i) in steps" :key="s.key" class="rounded-md p-3 text-sm" :class="s.state === 'current' ? 'bg-accent-tint' : 'bg-paper-3'">
                            <p class="flex items-center gap-2 font-medium text-ink">
                                <span class="figure inline-flex size-6 shrink-0 items-center justify-center rounded-full text-[0.8125rem]" :class="s.state === 'done' ? 'bg-success-tint text-success-ink' : 'bg-paper-2 text-ink'">{{ s.state === 'done' ? '✓' : i + 1 }}</span>
                                {{ t('epay.step_' + s.key) }}
                            </p>
                            <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('epay.step_' + s.key + '_hint') }}</p>
                            <p v-if="s.key === 'contract' && s.state !== 'done'" class="mt-1 text-[0.8125rem]" :class="building.bulstat ? 'text-ink' : 'text-warn-ink'">{{ building.bulstat ? t('epay.step_contract_bulstat', { bulstat: building.bulstat }) : t('epay.step_contract_no_bulstat') }}</p>
                        </li>
                    </ol>
                    <details class="group mt-4 rounded-md bg-paper-3 px-3">
                        <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 text-sm font-medium text-ink [&::-webkit-details-marker]:hidden">{{ t('epay.need_title') }}<svg class="size-4 shrink-0 text-ink-2 transition-transform duration-(--dur-micro) group-open:rotate-180" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg></summary>
                        <ul class="list-disc space-y-1 pb-3 ps-5 text-sm text-ink-2"><li v-for="n in ['need_1', 'need_2', 'need_3', 'need_4']" :key="n">{{ t('epay.' + n) }}</li></ul>
                    </details>
                </Panel>

                <form novalidate v-if="can.configure" class="print:hidden" @submit.prevent="submit">
                    <Panel :title="t('epay.setup_title')">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <FormField for="merchant_id" :label="t('epay.kin')" :error="form.errors.merchant_id" :hint="t('epay.kin_hint')"><TextInput id="merchant_id" inputmode="numeric" class="figure block w-full" v-model="form.merchant_id" required /></FormField>
                            <FormField for="display_name" :label="t('epay.display_name')" :error="form.errors.display_name" :hint="t('epay.display_name_hint')"><TextInput id="display_name" class="block w-full" v-model="form.display_name" /></FormField>
                            <FormField for="secret" :label="t('epay.secret')" :error="form.errors.secret" :hint="merchant ? t('epay.secret_keep') : t('epay.secret_hint')" class="sm:col-span-2">
                                <TextInput id="secret" type="password" autocomplete="new-password" class="figure block w-full" v-model="form.secret" :required="!merchant" />
                            </FormField>
                            <FormField for="bank_account_id" :label="t('epay.bank_account')" :error="form.errors.bank_account_id" :hint="t('epay.bank_account_hint')" class="sm:col-span-2">
                                <SelectInput id="bank_account_id" v-model="form.bank_account_id"><option value="">—</option><option v-for="a in bank_accounts" :key="a.id" :value="a.id">{{ a.label }}</option></SelectInput>
                            </FormField>
                            <div class="sm:col-span-2">
                                <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.active" type="checkbox" :class="checkbox" :disabled="!merchant && !form.merchant_id" />{{ t('epay.active') }}</label>
                                <p class="text-[0.8125rem] text-muted">{{ t('epay.active_hint') }}</p>
                            </div>
                        </div>
                    </Panel>
                    <FormActions><PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton></FormActions>
                </form>

                <Panel v-else-if="merchant" :title="t('epay.setup_title')" class="print:hidden">
                    <dl class="grid gap-3 text-sm sm:grid-cols-2">
                        <div><dt class="text-ink-2">{{ t('epay.kin') }}</dt><dd class="figure font-medium text-ink">{{ merchant.merchant_id }}</dd></div>
                        <div><dt class="text-ink-2">{{ t('epay.display_name') }}</dt><dd class="font-medium text-ink">{{ merchant.display_name || '—' }}</dd></div>
                    </dl>
                    <p class="mt-3 text-[0.8125rem] text-muted">{{ t('epay.configure_denied') }}</p>
                </Panel>

                <Panel v-if="merchant?.demo" :title="t('epay.demo_title')" class="print:hidden">
                    <p class="-mt-1 mb-4 text-sm text-ink-2">{{ t('epay.demo_hint') }}</p>
                    <dl class="text-sm">
                        <dt class="text-ink-2">{{ t('epay.url') }}</dt>
                        <dd class="flex flex-wrap items-center justify-between gap-2"><span class="figure break-all font-medium text-ink">{{ notification_url }}</span><SecondaryButton type="button" @click="copy('url', notification_url)">{{ copied === 'url' ? t('portal.copied') : t('portal.copy') }}</SecondaryButton></dd>
                    </dl>
                </Panel>

                <Panel v-else-if="email" :title="t('epay.email_title')" class="print:hidden">
                    <p class="-mt-1 mb-4 text-sm text-ink-2">{{ t('epay.email_hint') }}</p>
                    <dl class="space-y-3 text-sm">
                        <div>
                            <dt class="text-ink-2">{{ t('epay.url') }}</dt>
                            <dd class="flex flex-wrap items-center justify-between gap-2"><span class="figure break-all font-medium text-ink">{{ notification_url }}</span><SecondaryButton type="button" @click="copy('url', notification_url)">{{ copied === 'url' ? t('portal.copied') : t('portal.copy') }}</SecondaryButton></dd>
                        </div>
                        <div>
                            <dt class="text-ink-2">{{ t('epay.email_to') }}: <span class="font-medium text-ink">{{ email.to }}</span></dt>
                            <dd class="mt-1"><p class="font-medium text-ink">{{ email.subject }}</p><pre class="mt-1 whitespace-pre-wrap break-words rounded-md bg-paper-3 p-3 font-sans text-ink">{{ email.body }}</pre></dd>
                        </div>
                    </dl>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <a :href="mailto" class="inline-flex min-h-11 items-center justify-center rounded-md border border-transparent bg-primary px-4 text-sm font-medium text-on-primary transition-colors duration-(--dur-micro) hover:bg-primary-hover sm:min-h-10">{{ t('epay.email_open') }}</a>
                        <SecondaryButton type="button" @click="copy('mail', email.subject + '\n\n' + email.body)">{{ copied === 'mail' ? t('portal.copied') : t('epay.email_copy') }}</SecondaryButton>
                    </div>
                </Panel>

                <Panel v-if="merchant && can.configure" :title="t('epay.self_test_title')" class="print:hidden">
                    <p class="-mt-1 mb-4 text-sm text-ink-2">{{ t('epay.self_test_hint') }}</p>
                    <FormField for="test_unit" :label="t('epay.self_test_unit')" class="mb-4 max-w-sm">
                        <SelectInput id="test_unit" v-model="testUnit"><option value="">{{ t('epay.self_test_unit_auto') }}</option><option v-for="u in units" :key="u.id" :value="u.id">{{ u.label }}</option></SelectInput>
                    </FormField>
                    <div v-if="self_test" class="mb-4 space-y-3">
                        <div v-for="kind in ['billing', 'web']" :key="kind" class="rounded-md px-3 py-2 text-sm" :class="self_test[kind].ok ? 'bg-success-tint text-success-ink' : 'bg-error-tint text-error'" role="status">
                            <p class="font-medium">{{ t('epay.self_test_' + kind) }}: {{ self_test[kind].ok ? t('epay.self_test_ok') : t('epay.self_test_failed') }}</p>
                            <p class="mt-1"><template v-for="(piece, n) in self_test[kind].message.split('**')" :key="n"><strong v-if="n % 2" class="font-semibold">{{ piece }}</strong><template v-else>{{ piece }}</template></template></p>
                            <template v-if="self_test[kind].parts?.length">
                                <p class="mt-2">{{ t('epay.self_test_parts') }}</p>
                                <ul class="figure mt-1 space-y-0.5">
                                    <li v-for="(part, i) in self_test[kind].parts" :key="i" class="flex justify-between gap-4"><span>{{ part.title }}</span><strong class="font-semibold">{{ part.amount }}</strong></li>
                                </ul>
                            </template>
                            <p v-if="!self_test[kind].https" class="mt-1">{{ t('epay.self_test_no_https') }}</p>
                            <p class="figure mt-1 text-[0.8125rem] opacity-80"><span class="break-all">{{ self_test[kind].url }}</span><template v-if="self_test[kind].ms !== null"> · {{ t('epay.self_test_meta', { at: self_test.at, ms: self_test[kind].ms }) }}</template></p>
                        </div>
                    </div>
                    <PrimaryButton type="button" :disabled="testing" @click="runTest">{{ testing ? t('epay.self_test_running') : t('epay.self_test_run') }}</PrimaryButton>
                </Panel>

                <Unmatched v-if="unmatched.length" :notifications="unmatched" :units="units" :currency="currency" :can-record="can.record" :errors="errors()" />

                <Payout v-if="in_transit.length || settlements.length" :payments="in_transit.map((p) => ({ ...p }))" :transfers="transfers" :settlements="settlements" :currency="currency" :can-record="can.record" :can-void="can.void" :errors="errors()" />

                <Numbers :numbers="numbers" :merchant-name="merchant?.display_name || building.name" />
            </template>
        </div>
    </AuthenticatedLayout>
</template>
