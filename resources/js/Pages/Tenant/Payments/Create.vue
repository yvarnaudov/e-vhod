<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import TextInput from '@/Components/TextInput.vue';
import UnitPicker from '@/Components/UnitPicker.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ units: Array, persons: Array, methods: Array, unit_id: String, today: String });

const currency = usePage().props.auth.tenant.currency;

const form = useForm({
    unit_id: props.unit_id ?? '',
    amount: '',
    method: 'bank_transfer',
    received_on: props.today,
    reference: '',
    payer_person_id: '',
    note: '',
    allocations: [],
});
useLeaveGuard(form);

// Outstanding charges with the system's automatic proposal; the cashier may edit the amounts.
const charges = ref([]);
const credit = ref('0.00');
const edits = ref({});

const loadPreview = async () => {
    if (!form.unit_id) {
        charges.value = [];
        return;
    }

    const query = new URLSearchParams({ unit: form.unit_id, amount: form.amount || '0' });
    const response = await fetch(route('tenant.payments.allocation-preview') + '?' + query, { headers: { Accept: 'application/json' } });
    if (!response.ok) return;

    const body = await response.json();
    charges.value = body.charges;
    credit.value = body.credit;
    edits.value = Object.fromEntries(body.charges.map((c) => [c.id, c.suggested]));
};

watch(() => [form.unit_id, form.amount], loadPreview, { immediate: true });

const toMinor = (v) => Math.round(Number(String(v || '0').replace(',', '.')) * 100);
const allocatedMinor = computed(() => Object.values(edits.value).reduce((sum, v) => sum + toMinor(v), 0));
const advanceMinor = computed(() => toMinor(form.amount) - allocatedMinor.value);

const submit = () => {
    form.transform((data) => ({
        ...data,
        payer_person_id: data.payer_person_id || null,
        // Always send the (possibly edited) allocation so what the cashier saw is what is stored.
        allocations: charges.value
            .filter((c) => toMinor(edits.value[c.id]) > 0)
            .map((c) => ({ charge_id: c.id, amount: String(edits.value[c.id]) })),
    })).post(route('tenant.payments.store'));
};

// Mobile first: one column on a phone, two from `sm:`.
const select = 'mt-1 block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
</script>

<template>
    <Head :title="t('payments.add')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.payments.index')" :back-label="t('payments.title')">{{ t('payments.add') }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate class="grid gap-4 rounded-lg bg-paper-2 p-4 shadow-panel sm:grid-cols-2 sm:p-6" @submit.prevent="submit">
                <div class="sm:col-span-2">
                    <InputLabel for="unit_id" :value="t('payments.unit')" />
                    <UnitPicker id="unit_id" v-model="form.unit_id" :units="units" required :placeholder="t('payments.select_unit')" class="mt-1" />
                    <InputError class="mt-2" :message="form.errors.unit_id" />
                </div>
                <div>
                    <InputLabel for="amount" :value="t('payments.amount')" />
                    <TextInput id="amount" inputmode="decimal" class="mt-1 block w-full" v-model="form.amount" required autofocus />
                    <InputError class="mt-2" :message="form.errors.amount" />
                </div>
                <div>
                    <InputLabel for="received_on" :value="t('payments.date')" />
                    <DateInput id="received_on" class="mt-1 block w-full" v-model="form.received_on" :max="today" required />
                    <InputError class="mt-2" :message="form.errors.received_on" />
                </div>
                <div>
                    <InputLabel for="method" :value="t('payments.method')" />
                    <select id="method" v-model="form.method" :class="select"><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select>
                </div>
                <div>
                    <InputLabel for="payer" :value="t('payments.payer')" />
                    <select id="payer" v-model="form.payer_person_id" :class="select">
                        <option value="">{{ t('payments.no_payer') }}</option><option v-for="p in persons" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <InputError class="mt-2" :message="form.errors.payer_person_id" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="reference" :value="t('payments.reference')" />
                    <TextInput id="reference" class="mt-1 block w-full" v-model="form.reference" />
                </div>

                <div v-if="form.unit_id" class="sm:col-span-2">
                    <h2 class="section-title text-base font-semibold text-ink">{{ t('payments.allocate') }}</h2>
                    <p class="mt-1 text-sm text-ink-2">{{ t('payments.allocate_hint') }}</p>
                    <p v-if="credit !== '0.00'" class="mt-2 text-sm font-medium text-link">{{ t('payments.existing_credit', { amount: money(credit, currency) }) }}</p>

                    <p v-if="!charges.length" class="mt-3 rounded-md bg-paper-3 px-3 py-3 text-sm text-ink-2">{{ t('payments.no_charges') }}</p>
                    <ul v-else class="mt-3 divide-y divide-rule rounded-md border border-rule">
                        <li v-for="c in charges" :key="c.id" class="grid grid-cols-[minmax(0,1fr)_7rem] items-center gap-x-3 gap-y-0.5 px-3 py-3 sm:grid-cols-[minmax(0,1fr)_auto_7rem]">
                            <p class="col-start-1 row-start-1 min-w-0 text-sm font-medium" :class="c.overdue ? 'text-error' : 'text-ink'">{{ c.description }} <span class="font-normal text-muted">({{ fdate(c.due_date) }})</span></p>
                            <p class="figure col-start-1 row-start-2 text-sm text-ink-2 sm:col-start-2 sm:row-start-1 sm:text-right">{{ t('payments.outstanding') }} {{ money(c.outstanding, currency) }}</p>
                            <input v-model="edits[c.id]" inputmode="decimal" :aria-label="`${t('payments.allocated')}: ${c.description}`" class="figure col-start-2 row-span-2 row-start-1 h-11 w-full rounded-md border-control bg-paper-2 text-right text-sm text-ink sm:col-start-3 sm:row-span-1 sm:h-10" />
                        </li>
                    </ul>
                    <p class="mt-3 text-sm" :class="advanceMinor < 0 ? 'font-medium text-error' : 'text-ink-2'">
                        {{ t('payments.advance') }}: <span class="figure font-medium">{{ money((advanceMinor / 100).toFixed(2), currency) }}</span>
                    </p>
                    <InputError class="mt-1" :message="form.errors.allocations" />
                </div>

                <div class="sm:col-span-2">
                    <InputLabel for="note" :value="t('payments.note')" />
                    <textarea id="note" rows="2" v-model="form.note" class="mt-1 block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                </div>

                <FormActions class="sm:col-span-2">
                    <SecondaryLink :href="route('tenant.payments.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing || advanceMinor < 0">{{ t('payments.record') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.section-title { min-width: 0; overflow-wrap: break-word; }
</style>
