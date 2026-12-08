<script setup>
import FileInput from '@/Components/FileInput.vue';
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import CategoriesModal from '@/Components/Expenses/CategoriesModal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import SuppliersModal from '@/Components/Expenses/SuppliersModal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ expense: Object, buildings: Array, funds: Array, categories: Array, suppliers: Array, can: Object, today: String, defaults: Object });

const form = useForm({
    building_id: props.expense?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    fund_id: props.expense?.fund_id ?? '',
    category_id: props.expense?.category_id ?? props.categories[0]?.id ?? '',
    supplier_id: props.expense?.supplier_id ?? '',
    amount: props.expense?.amount ?? '',
    incurred_on: props.expense?.incurred_on ?? props.today,
    paid_on: '',
    document_number: props.expense?.document_number ?? '',
    description: props.expense?.description ?? '',
    decision_ref: props.expense?.decision_ref ?? '',
    urgent_repair: props.expense?.urgent_repair ?? false,
    attachment: null,
});
useLeaveGuard(form);

const buildingFunds = computed(() => props.funds.filter((f) => f.building_id === form.building_id));
// Money of the fund «Ремонт и обновяване» is spent on a decision of the assembly (чл. 50, ал. 5), or at once for an urgent repair (чл. 49, ал. 1).
const isRepairFund = computed(() => props.funds.find((f) => f.id === form.fund_id)?.kind === 'repair');
const syncFund = () => {
    if (!buildingFunds.value.some((f) => f.id === form.fund_id)) form.fund_id = buildingFunds.value[0]?.id ?? '';
};
syncFund();

// Categories are managed in a window over the form. One just added is picked; if the picked one is deleted the first takes its place.
const categoriesOpen = ref(false);
const picked = (name) => {
    const added = props.categories.find((c) => c.name === name);
    if (added) form.category_id = added.id;
};
watch(() => props.categories, (list) => {
    if (!list.some((c) => c.id === form.category_id)) form.category_id = list[0]?.id ?? '';
});

// Same for the suppliers (a supplier is optional, so a deleted one just leaves the field empty).
const suppliersOpen = ref(false);
watch(() => props.suppliers, (list) => {
    if (form.supplier_id && !list.some((s) => s.id === form.supplier_id)) form.supplier_id = '';
});

const title = props.expense ? t('expenses.edit') : t('expenses.add');

const submit = () => {
    form.transform((data) => ({ ...data, supplier_id: data.supplier_id || null, paid_on: data.paid_on || null, _method: props.expense ? 'put' : 'post' }))
        .post(props.expense ? route('tenant.expenses.update', { expense: props.expense.id }) : route('tenant.expenses.store'), { forceFormData: true });
};

// Mobile first: one column on a phone, two from `sm:`.
const select = 'mt-1 block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.expenses.index')" :back-label="t('expenses.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate class="grid gap-4 rounded-lg bg-paper-2 p-4 shadow-panel sm:grid-cols-2 sm:p-6" @submit.prevent="submit">
                <div>
                    <InputLabel for="fund_id" :value="t('expenses.fund')" />
                    <select id="fund_id" v-model="form.fund_id" :class="select"><option v-for="f in buildingFunds" :key="f.id" :value="f.id">{{ f.name }}</option></select>
                    <InputError class="mt-2" :message="form.errors.fund_id" />
                </div>
                <div>
                    <div class="flex items-center justify-between gap-3">
                        <InputLabel for="category_id" :value="t('expenses.category')" />
                        <button type="button" class="-my-2 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-9" @click="categoriesOpen = true">{{ t('categories.manage') }}</button>
                    </div>
                    <select id="category_id" v-model="form.category_id" :class="select"><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                    <InputError class="mt-2" :message="form.errors.category_id" />
                </div>
                <div>
                    <div class="flex items-center justify-between gap-3">
                        <InputLabel for="supplier_id" :value="t('expenses.supplier')" />
                        <button v-if="can.suppliers" type="button" class="-my-2 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-9" @click="suppliersOpen = true">{{ t('suppliers.manage') }}</button>
                    </div>
                    <select id="supplier_id" v-model="form.supplier_id" :class="select"><option value="">{{ t('expenses.none') }}</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                    <InputError class="mt-2" :message="form.errors.supplier_id" />
                </div>
                <div>
                    <InputLabel for="amount" :value="t('expenses.amount')" />
                    <TextInput id="amount" inputmode="decimal" class="mt-1 block w-full" v-model="form.amount" required />
                    <InputError class="mt-2" :message="form.errors.amount" />
                </div>
                <div>
                    <InputLabel for="incurred_on" :value="t('expenses.incurred_on')" />
                    <DateInput id="incurred_on" :max="today" class="mt-1 block w-full" v-model="form.incurred_on" required />
                    <InputError class="mt-2" :message="form.errors.incurred_on" />
                </div>
                <div v-if="!expense">
                    <InputLabel for="paid_on" :value="t('expenses.paid_now')" />
                    <DateInput id="paid_on" :max="today" class="mt-1 block w-full" v-model="form.paid_on" />
                    <p class="mt-1 text-[0.8125rem] text-muted">{{ t('expenses.pay_later') }}</p>
                    <InputError class="mt-2" :message="form.errors.paid_on" />
                </div>
                <div>
                    <InputLabel for="document_number" :value="t('expenses.document_number')" />
                    <TextInput id="document_number" class="mt-1 block w-full" v-model="form.document_number" />
                </div>
                <div v-if="isRepairFund" class="sm:col-span-2">
                    <InputLabel for="decision_ref" :value="t('expenses.decision_ref')" />
                    <TextInput id="decision_ref" class="mt-1 block w-full" v-model="form.decision_ref" :required="!form.urgent_repair" />
                    <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('expenses.decision_hint') }}</p>
                    <label class="mt-1 flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.urgent_repair" type="checkbox" class="size-5 rounded" />{{ t('expenses.urgent_repair') }}</label>
                    <InputError class="mt-1" :message="form.errors.decision_ref" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="description" :value="t('expenses.description')" />
                    <textarea id="description" rows="2" v-model="form.description" class="mt-1 block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="attachment" :value="t('expenses.attachment')" />
                    <FileInput id="attachment" accept=".pdf,.jpg,.jpeg,.png" class="mt-1" v-model="form.attachment" />
                    <InputError class="mt-2" :message="form.errors.attachment" />
                </div>

                <FormActions class="sm:col-span-2">
                    <SecondaryLink :href="expense ? route('tenant.expenses.show', { expense: expense.id }) : route('tenant.expenses.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>

        <CategoriesModal :show="categoriesOpen" :categories="categories" @close="categoriesOpen = false" @added="picked" />
        <SuppliersModal v-if="can.suppliers" :show="suppliersOpen" :suppliers="suppliers" @close="suppliersOpen = false" @added="(id) => id && (form.supplier_id = id)" />
    </AuthenticatedLayout>
</template>
