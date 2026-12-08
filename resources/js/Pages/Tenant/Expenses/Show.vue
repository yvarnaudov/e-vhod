<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ReasonForm from '@/Components/ReasonForm.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money, fdate } from '@/money';
import { live } from '@/live';
import { t } from '@/i18n';

const props = defineProps({ expense: Object, can: Object, today: String, documents: Array, can_documents: Object });

const e = live(props, 'expense');
const errors = () => usePage().props.errors;

const payForm = useForm({ paid_on: props.today });
const pay = () => payForm.post(route('tenant.expenses.pay', { expense: e.id }), { preserveScroll: true });
const approve = () => router.post(route('tenant.expenses.approve', { expense: e.id }), {}, { preserveScroll: true });

const voiding = ref(false);
const voidIt = (reason) => router.post(route('tenant.expenses.void', { expense: e.id }), { reason }, { preserveScroll: true, onSuccess: () => (voiding.value = false) });

const canVoid = computed(() => (e.status === 'paid' ? props.can.void_paid : props.can.manage && ['draft', 'approved'].includes(e.status)));

const chip = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-sm font-medium';
const tone = { draft: 'bg-warn-tint text-warn-ink', approved: 'bg-paper-3 text-ink', paid: 'bg-success-tint text-success-ink', void: 'bg-paper-3 text-muted' };
</script>

<template>
    <Head :title="`${e.category} · ${e.incurred_on}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <Link :href="route('tenant.expenses.index')" class="inline-flex min-h-8 items-center gap-1 text-sm font-medium text-link hover:underline">
                        <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5l-5 5 5 5" /></svg>{{ t('expenses.title') }}
                    </Link>
                    <h1 class="expense-title mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span>{{ e.category }}</span>
                        <span :class="[chip, tone[e.status] ?? tone.approved]">{{ e.status_label }}</span>
                    </h1>
                </div>
                <SecondaryLink v-if="can.manage && e.editable" :href="route('tenant.expenses.edit', { expense: e.id })">{{ t('common.edit') }}</SecondaryLink>
            </div>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <dl class="grid gap-x-6 gap-y-4 rounded-lg bg-paper-2 p-4 shadow-panel sm:grid-cols-2 sm:p-6">
                <div class="sm:col-span-2"><dt class="text-sm text-ink-2">{{ t('expenses.amount') }}</dt><dd class="figure mt-1 text-3xl font-semibold">{{ money(e.amount, e.currency) }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('expenses.building') }}</dt><dd class="mt-0.5">{{ e.building }}</dd></div>
                <div>
                    <dt class="text-sm text-ink-2">{{ t('expenses.fund') }}</dt>
                    <dd class="mt-0.5"><Link :href="route('tenant.funds.show', { fund: e.fund_id })" class="font-medium text-link hover:underline">{{ e.fund }}</Link>
                        <span class="block text-sm text-ink-2">{{ t('expenses.fund_balance') }}: <span class="figure">{{ money(e.fund_balance, e.currency) }}</span></span></dd>
                </div>
                <div><dt class="text-sm text-ink-2">{{ t('expenses.supplier') }}</dt><dd class="mt-0.5">{{ e.supplier ?? '—' }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('expenses.incurred_on') }}</dt><dd class="figure mt-0.5">{{ fdate(e.incurred_on) }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('expenses.paid_on') }}</dt><dd class="figure mt-0.5">{{ fdate(e.paid_on) ?? '—' }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('expenses.document_number') }}</dt><dd class="mt-0.5 break-words">{{ e.document_number ?? '—' }}</dd></div>
                <div v-if="e.decision_ref || e.urgent_repair || e.missing_decision"><dt class="text-sm text-ink-2">{{ t('expenses.decision_ref') }}</dt><dd class="mt-0.5 break-words" :class="e.missing_decision ? 'text-warn-ink' : ''">{{ e.missing_decision ? t('expenses.no_decision') : (e.decision_ref || t('expenses.urgent_repair_short')) }}<span v-if="e.decision_ref && e.urgent_repair" class="text-ink-2"> · {{ t('expenses.urgent_repair_short') }}</span></dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('expenses.created_by') }}</dt><dd class="mt-0.5">{{ e.created_by ?? '—' }}</dd></div>
                <div v-if="e.approved_by"><dt class="text-sm text-ink-2">{{ t('expenses.approved_by') }}</dt><dd class="mt-0.5">{{ e.approved_by }} <span class="figure text-ink-2">({{ e.approved_at }})</span></dd></div>
                <div v-if="e.description" class="sm:col-span-2"><dt class="text-sm text-ink-2">{{ t('expenses.description') }}</dt><dd class="mt-0.5">{{ e.description }}</dd></div>
                <div v-if="e.status === 'void'" class="rounded-md bg-error-tint p-3 text-sm text-error sm:col-span-2">{{ t('expenses.void_reason') }}: {{ e.void_reason }}</div>
            </dl>

            <section v-if="can_documents.view" class="overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <div class="flex flex-wrap items-center justify-between gap-2 px-4 pt-4 sm:px-6">
                    <h2 class="expense-title text-base font-semibold text-ink">{{ t('documents.for_this') }}</h2>
                    <Link v-if="can_documents.manage" :href="route('tenant.documents.create', { target_type: 'expense', target_id: e.id })" class="inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-8">{{ t('documents.add') }}</Link>
                </div>
                <p v-if="!documents.length" class="px-4 py-4 text-sm text-ink-2 sm:px-6">{{ t('common.empty') }}</p>
                <ul v-else class="mt-2 divide-y divide-rule text-sm">
                    <li v-for="d in documents" :key="d.id" class="px-4 py-3 sm:px-6">
                        <a :href="route('tenant.documents.download', { document: d.id })" class="font-medium text-link hover:underline">{{ d.name }}</a>
                        <p class="mt-0.5 flex flex-wrap gap-x-3 text-ink-2"><span>{{ d.category_label }}</span><span class="figure">{{ d.size }}</span><span class="figure">{{ fdate(d.created_at) }}</span></p>
                    </li>
                </ul>
            </section>

            <InputError v-if="errors().expense" :message="errors().expense" />

            <section v-if="e.status === 'draft' && can.approve" class="rounded-lg bg-warn-tint p-4">
                <PrimaryButton type="button" class="w-full sm:w-auto" @click="approve">{{ t('expenses.approve') }}</PrimaryButton>
            </section>

            <section v-if="e.status === 'approved' && can.manage" class="rounded-lg bg-paper-2 p-4 shadow-panel sm:p-6">
                <form class="grid gap-3 sm:flex sm:flex-wrap sm:items-end" @submit.prevent="pay">
                    <div>
                        <label for="paid_on" class="mb-1 block text-sm text-ink-2">{{ t('expenses.paid_on') }}</label>
                        <DateInput id="paid_on" v-model="payForm.paid_on" :max="today" :min="e.incurred_on" required class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10 sm:w-auto" />
                    </div>
                    <PrimaryButton :disabled="payForm.processing">{{ t('expenses.pay') }}</PrimaryButton>
                    <InputError :message="payForm.errors.paid_on" />
                </form>
            </section>

            <section v-if="canVoid" class="overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <div v-if="!voiding" class="p-2 sm:px-4">
                    <button type="button" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-error transition-colors duration-(--dur-micro) hover:bg-error-tint active:bg-error-tint" @click="voiding = true">{{ t('expenses.void') }}</button>
                </div>
                <ReasonForm v-else :placeholder="t('expenses.void_reason')" :action="t('expenses.void')" @confirm="voidIt" @cancel="voiding = false" />
            </section>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.expense-title { min-width: 0; overflow-wrap: break-word; }
</style>
