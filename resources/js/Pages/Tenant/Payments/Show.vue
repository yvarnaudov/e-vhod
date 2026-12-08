<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ReasonForm from '@/Components/ReasonForm.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ payment: Object, can: Object });

const voiding = ref(false);
const voidIt = (reason) => router.post(route('tenant.payments.void', { payment: props.payment.id }), { reason }, { preserveScroll: true, onSuccess: () => (voiding.value = false) });
</script>

<template>
    <Head :title="`${t('payments.receipt')} ${payment.receipt_number}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <Link :href="route('tenant.payments.index')" class="inline-flex min-h-8 items-center gap-1 text-sm font-medium text-link hover:underline">
                        <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5l-5 5 5 5" /></svg>{{ t('payments.title') }}
                    </Link>
                    <h1 class="receipt-title mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span>{{ t('payments.receipt') }} <span class="figure">{{ payment.receipt_number }}</span></span>
                        <span v-if="payment.void" class="inline-flex items-center rounded-full bg-error-tint px-2.5 py-0.5 text-sm font-medium text-error">{{ t('payments.void') }}</span>
                    </h1>
                </div>
                <SecondaryLink external :href="route('tenant.payments.receipt', { payment: payment.id })">{{ t('payments.print') }}</SecondaryLink>
            </div>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <dl class="grid gap-x-6 gap-y-4 rounded-lg bg-paper-2 p-4 shadow-panel sm:grid-cols-2 sm:p-6">
                <div class="sm:col-span-2"><dt class="text-sm text-ink-2">{{ t('payments.amount') }}</dt><dd class="figure mt-1 text-3xl font-semibold">{{ money(payment.amount, payment.currency) }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('payments.unit') }}</dt><dd class="mt-0.5"><Link :href="route('tenant.units.show', { unit: payment.unit_id })" class="font-medium text-link hover:underline">{{ payment.unit }}</Link></dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('payments.date') }}</dt><dd class="figure mt-0.5">{{ fdate(payment.received_on) }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('payments.method') }}</dt><dd class="mt-0.5">{{ payment.method_label }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('payments.payer') }}</dt><dd class="mt-0.5">{{ payment.payer ?? '—' }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('payments.recorded_by') }}</dt><dd class="mt-0.5">{{ payment.recorded_by ?? '—' }}</dd></div>
                <div><dt class="text-sm text-ink-2">{{ t('payments.reference') }}</dt><dd class="mt-0.5 break-words">{{ payment.reference ?? '—' }}</dd></div>
                <div v-if="payment.note" class="sm:col-span-2"><dt class="text-sm text-ink-2">{{ t('payments.note') }}</dt><dd class="mt-0.5">{{ payment.note }}</dd></div>
                <div v-if="payment.void" class="rounded-md bg-error-tint p-3 text-sm text-error sm:col-span-2">{{ t('payments.void_reason') }}: {{ payment.void_reason }}</div>
            </dl>

            <section class="overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <h2 class="section-title px-4 pt-4 text-base font-semibold text-ink sm:px-6">{{ t('payments.covers') }}</h2>
                <ul class="mt-2 divide-y divide-rule text-sm">
                    <li v-for="a in payment.allocations" :key="a.id" class="flex items-start justify-between gap-4 px-4 py-3 sm:px-6"><span class="min-w-0">{{ a.description }}</span><span class="figure shrink-0 font-medium">{{ money(a.amount, payment.currency) }}</span></li>
                    <li v-if="payment.unallocated !== '0.00'" class="flex items-start justify-between gap-4 px-4 py-3 text-link sm:px-6"><span>{{ t('payments.advance') }}</span><span class="figure shrink-0 font-medium">{{ money(payment.unallocated, payment.currency) }}</span></li>
                </ul>
            </section>

            <section v-if="can.void && !payment.void" class="overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <div v-if="!voiding" class="p-2 sm:px-4">
                    <button type="button" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-error transition-colors duration-(--dur-micro) hover:bg-error-tint active:bg-error-tint" @click="voiding = true">{{ t('payments.void_action') }}</button>
                </div>
                <ReasonForm v-else :placeholder="t('payments.void_reason')" :action="t('payments.void_action')" @confirm="voidIt" @cancel="voiding = false" />
            </section>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.section-title, .receipt-title { min-width: 0; overflow-wrap: break-word; }
</style>
