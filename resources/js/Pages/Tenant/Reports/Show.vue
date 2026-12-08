<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { t } from '@/i18n';

const props = defineProps({
    type: String, title: String, subtitle: Array, currency: String, sections: Array, filters: Array, values: Object,
    buildings: Array, funds: Array, years: Array, pdf_allowed: Boolean,
});

const f = reactive({ ...props.values });
const has = (key) => props.filters.includes(key);
const buildingFunds = computed(() => props.funds.filter((x) => x.building_id === f.building_id));

const query = (extra = {}) => {
    const params = {
        building_id: f.building_id, fund_id: has('f') ? f.fund_id : '', from: has('p') ? f.from : '', to: has('p') ? f.to : '',
        month: has('mo') ? f.month : '', as_of: has('d') ? f.as_of : '', year: has('y') ? f.year : '', min: has('m') ? f.min : '', ...extra,
    };

    return Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
};

const print = () => window.print();
const run = () => router.get(route('tenant.reports.show', { type: props.type }), query(), { preserveState: true });
const csvUrl = computed(() => route('tenant.reports.show', { type: props.type, ...query({ format: 'csv' }) }));
const pdfUrl = computed(() => route('tenant.reports.show', { type: props.type, ...query({ format: 'pdf' }) }));

// Mobile first: the base styles are the phone layout, `sm:` and `lg:` widen it.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
const label = 'mb-1 block text-sm text-ink-2';
const align = (c) => (c.align === 'right' ? 'whitespace-nowrap text-right' : 'text-left');
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between print:hidden">
                <div class="min-w-0">
                    <Link :href="route('tenant.reports.index')" class="inline-flex min-h-8 items-center gap-1 text-sm font-medium text-link hover:underline">
                        <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5l-5 5 5 5" /></svg>{{ t('reports.title') }}
                    </Link>
                    <h1 class="report-heading mt-1">{{ title }}</h1>
                </div>
                <div class="flex flex-wrap gap-2">
                    <SecondaryLink external :href="csvUrl">{{ t('reports.csv') }}</SecondaryLink>
                    <SecondaryLink v-if="pdf_allowed" external :href="pdfUrl">{{ t('reports.pdf') }}</SecondaryLink>
                    <span v-else class="inline-flex min-h-11 cursor-not-allowed items-center gap-1.5 rounded-md border border-rule bg-paper-3 px-4 text-sm font-medium text-muted sm:min-h-10" :title="t('reports.pdf_locked')">
                        <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4.5" y="9" width="11" height="8" rx="1.5" /><path d="M7 9V6.5a3 3 0 016 0V9" /></svg>{{ t('reports.pdf') }}
                    </span>
                    <SecondaryButton type="button" @click="print">{{ t('reports.print') }}</SecondaryButton>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-end print:hidden" @submit.prevent="run">
                <div v-if="has('b') && buildings.length > 1" class="col-span-2 sm:col-span-1">
                    <label for="rep-building" :class="label">{{ t('reports.building') }}</label>
                    <select id="rep-building" v-model="f.building_id" :class="[field, 'lg:w-auto']" @change="f.fund_id = ''">
                        <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                </div>
                <div v-if="has('f')" class="col-span-2 sm:col-span-1">
                    <label for="rep-fund" :class="label">{{ t('reports.fund') }}</label>
                    <select id="rep-fund" v-model="f.fund_id" :class="[field, 'lg:w-auto']"><option value="">{{ t('reports.all_funds') }}</option><option v-for="x in buildingFunds" :key="x.id" :value="x.id">{{ x.name }}</option></select>
                </div>
                <template v-if="has('p')">
                    <div><label for="rep-from" :class="label">{{ t('reports.from') }}</label><DateInput id="rep-from" v-model="f.from" :class="[field, 'lg:w-auto']" /></div>
                    <div><label for="rep-to" :class="label">{{ t('reports.to') }}</label><DateInput id="rep-to" v-model="f.to" :class="[field, 'lg:w-auto']" /></div>
                </template>
                <div v-if="has('mo')"><label for="rep-month" :class="label">{{ t('reports.month') }}</label><DateInput id="rep-month" v-model="f.month" type="month" :class="[field, 'lg:w-auto']" /></div>
                <div v-if="has('d')"><label for="rep-asof" :class="label">{{ t('reports.as_of') }}</label><DateInput id="rep-asof" v-model="f.as_of" :class="[field, 'lg:w-auto']" /></div>
                <div v-if="has('y')">
                    <label for="rep-year" :class="label">{{ t('reports.year') }}</label>
                    <select id="rep-year" v-model="f.year" :class="[field, 'lg:w-auto']"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select>
                </div>
                <div v-if="has('m')"><label for="rep-min" :class="label">{{ t('reports.min_overdue') }}</label><input id="rep-min" v-model="f.min" inputmode="decimal" :class="[field, 'lg:w-28']" /></div>
                <PrimaryButton class="col-span-2 sm:col-span-1">{{ t('reports.run') }}</PrimaryButton>
            </form>

            <p v-if="type === 'monthly'" class="rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink print:hidden">{{ t('reports.monthly_notice') }}</p>

            <div>
                <h2 class="report-heading text-lg font-semibold text-ink">{{ title }}</h2>
                <p v-for="line in subtitle" :key="line" class="mt-0.5 text-sm text-ink-2">{{ line }}</p>
                <p class="mt-0.5 text-sm text-muted">{{ t('reports.currency') }}: {{ currency }}</p>
            </div>

            <section v-for="section in sections" :key="section.title" class="overflow-hidden rounded-lg bg-paper-2 shadow-panel print:overflow-visible print:shadow-none">
                <h3 class="report-heading px-4 pt-4 text-base font-semibold text-ink">{{ section.title }}</h3>
                <div class="mt-2 overflow-x-auto print:overflow-visible">
                    <table class="min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-paper-3 text-ink-2">
                            <tr><th v-for="c in section.columns" :key="c.key" scope="col" class="px-4 py-2.5 font-medium first:sticky first:start-0 first:max-w-44 first:bg-paper-3 print:first:static" :class="align(c)">{{ c.label }}</th></tr>
                        </thead>
                        <tbody class="divide-y divide-rule">
                            <tr v-if="!section.rows.length"><td :colspan="section.columns.length" class="px-4 py-6 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                            <tr v-for="(row, i) in section.rows" :key="i">
                                <td v-for="c in section.columns" :key="c.key" class="px-4 py-2 first:sticky first:start-0 first:max-w-44 first:bg-paper-2 print:first:static" :class="[align(c), c.align === 'right' ? 'figure' : '']">{{ row[c.key] }}</td>
                            </tr>
                        </tbody>
                        <tfoot v-if="section.totals">
                            <tr class="border-t-2 border-control font-semibold">
                                <td v-for="c in section.columns" :key="c.key" class="bg-paper-3 px-4 py-2.5 first:sticky first:start-0 first:max-w-44 print:first:static" :class="[align(c), c.align === 'right' ? 'figure' : '']">{{ section.totals[c.key] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.report-heading { min-width: 0; overflow-wrap: break-word; }

/* On paper a table runs over several pages: a row is never cut in two, the header repeats, and the totals are printed once, under the last row. */
@media print {
    tr { break-inside: avoid; }
    thead { display: table-header-group; }
    tfoot { display: table-row-group; }
    .report-heading { break-after: avoid; }
}
</style>
