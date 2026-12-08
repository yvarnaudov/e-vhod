<script setup>
import { computed } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { fdate, money } from '@/money';
import { t } from '@/i18n';
import { editActiveBuilding } from '@/Components/Buildings/editBuilding';

const props = defineProps({ stats: Object, structure: { type: Object, default: null } });

const page = usePage();
const user = page.props.auth.user;
const currency = page.props.auth.tenant.currency;

const has = (key) => props.stats[key] !== undefined;
const hasLedger = computed(() => has('outstanding') || has('overdue') || has('collected_month'));

// The overdue share is drawn from the two figures the screen already shows: what is overdue against what is owed in all.
const overdueShare = computed(() => {
    if (!has('outstanding') || !has('overdue')) return null;
    const owed = Number(props.stats.outstanding);
    const late = Number(props.stats.overdue);
    if (!Number.isFinite(owed) || !Number.isFinite(late) || owed <= 0) return null;

    return Math.min(late / owed, 1);
});
// Bulgarian notation: a non-breaking space before the percent sign.
const percent = computed(() => `${Math.round((overdueShare.value ?? 0) * 100)} %`);
// What is owed and not yet late: the rest of the bar.
const notOverdue = computed(() => (has('outstanding') && has('overdue') ? Math.max(Number(props.stats.outstanding) - Number(props.stats.overdue), 0).toFixed(2) : null));

const icons = {
    signals: 'M12 4l9 16H3zM12 10v4M12 17h.01',
    surveys: 'M6 3h12v18H6zM9 8h6M9 12h6M9 16h3',
    contracts: 'M7 3h7l5 5v13H7zM14 3v5h5M10 15c1-2 2 2 3 0s2 1 3-1',
};

const attention = computed(() => [
    has('open_signals') && { key: 'open_signals', icon: 'signals', href: route('tenant.signals.index'), count: props.stats.open_signals },
    has('open_surveys') && { key: 'open_surveys', icon: 'surveys', href: route('tenant.surveys.index'), count: props.stats.open_surveys },
    has('expiring_contracts') && { key: 'expiring_contracts', icon: 'contracts', href: route('tenant.contracts.index', { state: 'expiring' }), count: props.stats.expiring_contracts },
].filter(Boolean));

const card = 'overflow-hidden rounded-lg bg-paper-2 shadow-panel';
const link = 'font-semibold text-link underline-offset-4 hover:underline';
const label = 'text-[0.9375rem] text-muted';
// A list row is one link: the whole row, not only its text.
const row = 'flex min-h-14 items-center justify-between gap-4 px-6 py-4 transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3';
const pill = (n) => ['figure inline-block min-w-7 rounded-full px-2.5 py-0.5 text-center text-sm font-bold', n ? 'bg-warn-tint text-warn-ink' : 'bg-paper-3 text-muted'];
</script>

<template>
    <Head :title="t('dashboard.title')" />

    <AuthenticatedLayout>
        <template #header>
            <!-- The greeting and the name on lines of their own: a long name wraps under the greeting instead of breaking the sentence. -->
            <h1 class="dashboard-title"><span class="block font-sans text-lg font-normal leading-snug text-muted">{{ t('dashboard.welcome') }}</span>{{ user.name }}</h1>
        </template>

        <div class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <!-- The professional manager's register entry and insurance (ЗУЕС чл. 47б–47в): shown only to those who can fix it, only when something is missing, expired or about to expire. -->
            <section v-if="has('manager_register')" class="rounded-(--radius-banner) bg-warn-tint px-5 py-4 text-warn-ink" role="status">
                <h2 class="text-base font-semibold">{{ t('dashboard.manager_register_title') }}</h2>
                <ul class="mt-1 space-y-1 text-sm">
                    <li v-for="p in stats.manager_register" :key="p.kind">{{ t(`dashboard.manager_register.${p.kind}_${p.state}`, { date: fdate(p.date) }) }}</li>
                </ul>
                <Link :href="route('tenant.settings.edit')" class="mt-2 inline-flex min-h-11 items-center text-sm font-medium underline underline-offset-4 sm:min-h-8">{{ t('dashboard.manager_register_fix') }}</Link>
            </section>

            <!-- The deadlines the law puts on the board (ЗУЕС чл. 12, 19, 23): a mandate or a manager's contract ending, no assembly for a year. -->
            <section v-if="has('duties')" class="rounded-(--radius-banner) bg-warn-tint px-5 py-4 text-warn-ink" role="status">
                <h2 class="text-base font-semibold">{{ t('dashboard.duties_title') }}</h2>
                <ul class="mt-1 space-y-1 text-sm"><li v-for="(d, i) in stats.duties" :key="i" :class="d.overdue ? 'font-medium' : ''"><Link v-if="d.href" :href="d.href" class="underline underline-offset-4">{{ d.text }}</Link><template v-else>{{ d.text }}</template></li></ul>
                <Link :href="route('tenant.assemblies.index')" class="mt-2 inline-flex min-h-11 items-center text-sm font-medium underline underline-offset-4 sm:min-h-8">{{ t('dashboard.duties_link') }}</Link>
            </section>

            <div class="grid gap-5 lg:grid-cols-[minmax(0,5fr)_minmax(0,3fr)] lg:items-stretch">
                <!-- The money: what is owed in all is the biggest figure on the screen; below it the share that is late and the rest. -->
                <section v-if="hasLedger" :class="[card, 'p-6']">
                    <template v-if="has('outstanding')">
                        <Link :href="route('tenant.charges.index', { period: 'all', status: 'unpaid' })" class="block rounded-md">
                            <span :class="label">{{ t('dashboard.outstanding') }}</span>
                            <span class="metric-lg figure mt-1 block break-words text-ink">{{ money(stats.outstanding, currency) }}</span>
                        </Link>

                        <div v-if="overdueShare !== null" class="mt-5 flex h-2.5 gap-1" aria-hidden="true">
                            <div v-if="overdueShare > 0" class="h-full min-w-2.5 rounded-full bg-danger" :style="{ flexGrow: overdueShare }"></div>
                            <div v-if="overdueShare < 1" class="h-full rounded-full bg-accent" :style="{ flexGrow: 1 - overdueShare }"></div>
                        </div>
                    </template>

                    <div v-if="has('overdue')" class="mt-5 grid gap-x-8 gap-y-5 border-t border-rule pt-5 sm:grid-cols-2">
                        <Link :href="route('tenant.charges.index', { period: 'all', overdue: 1 })" class="block rounded-md">
                            <span :class="[label, 'flex items-center gap-2']"><span class="size-2 rounded-full bg-danger" aria-hidden="true"></span>{{ t('dashboard.overdue') }}</span>
                            <span :class="['metric-md figure mt-1 block break-words', stats.overdue === '0.00' ? 'text-ink' : 'text-error']">{{ money(stats.overdue, currency) }}</span>
                            <span class="figure mt-1 block text-[0.8125rem] text-muted">{{ t('dashboard.debtors', { count: stats.debtors }) }}<template v-if="overdueShare !== null"> · {{ t('dashboard.overdue_of_owed', { percent }) }}</template></span>
                        </Link>

                        <div v-if="notOverdue !== null">
                            <span :class="[label, 'flex items-center gap-2']"><span class="size-2 rounded-full bg-accent" aria-hidden="true"></span>{{ t('dashboard.not_overdue') }}</span>
                            <span class="metric-md figure mt-1 block break-words text-ink">{{ money(notOverdue, currency) }}</span>
                        </div>
                    </div>

                    <Link v-if="has('collected_month')" :href="route('tenant.payments.index')" :class="['block rounded-md', has('overdue') ? 'mt-5' : 'mt-5 border-t border-rule pt-5']">
                        <span :class="label">{{ t('dashboard.collected_month') }}</span>
                        <span class="metric-md figure mt-1 block break-words text-success-ink">{{ money(stats.collected_month, currency) }}</span>
                    </Link>
                </section>

                <section v-if="attention.length" :class="[card, 'p-6']">
                    <h2 class="card-title text-ink">{{ t('dashboard.attention') }}</h2>
                    <ul class="mt-3 space-y-1">
                        <li v-for="a in attention" :key="a.key">
                            <Link :href="a.href" class="-mx-2 flex min-h-14 items-center gap-3 rounded-md px-2 py-2 transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3">
                                <span class="inline-flex size-11 shrink-0 items-center justify-center rounded-md bg-paper-3 text-ink-2">
                                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[a.icon]" /></svg>
                                </span>
                                <span class="min-w-0 flex-1 text-[0.9375rem] font-medium text-ink">{{ t(`dashboard.${a.key}`) }}</span>
                                <span :class="pill(a.count)">{{ a.count }}</span>
                                <svg class="size-4 shrink-0 text-muted" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 5l5 5-5 5" /></svg>
                            </Link>
                        </li>
                    </ul>
                </section>
            </div>

            <!-- Shown only to who may manage the building; the button opens the building's modal on its registry tab. An information message: not red, not beige. -->
            <div v-if="structure?.registry" class="flex flex-col gap-3 rounded-(--radius-banner) border border-accent-tint-4 bg-accent-tint-1 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between" role="status">
                <div class="flex items-center gap-3 text-[0.9375rem] text-ink">
                    <svg class="size-5 shrink-0 text-accent" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 11v5M12 8h.01" /></svg>
                    <span>{{ t(`dashboard.registry_${structure.registry}`) }}</span>
                </div>
                <SecondaryButton class="shrink-0" @click="editActiveBuilding('registry')">{{ t('dashboard.registry_fix') }}</SecondaryButton>
            </div>

            <!-- The active building: the money kept apart in its funds, how many units, and how far the ideal parts add up. -->
            <div v-if="structure" class="grid gap-5 lg:grid-cols-[minmax(0,5fr)_minmax(0,3fr)] lg:items-start">
                <section v-if="structure.funds.length" :class="card">
                    <h2 class="card-title px-6 py-5 text-ink">{{ t('funds.title') }}</h2>
                    <ul class="divide-y divide-rule border-t border-rule">
                        <li v-for="f in structure.funds" :key="f.id">
                            <Link :href="route('tenant.funds.show', { fund: f.id })" :class="[row, 'flex-col items-start sm:flex-row sm:items-center']">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-semibold text-ink">{{ f.name }}</span>
                                    <span class="block text-[0.8125rem] text-muted">{{ f.kind_label }}</span>
                                </span>
                                <span class="text-sm text-muted">{{ t('funds.balance') }} <span class="metric-sm figure ms-1 align-middle text-ink">{{ money(f.balance, f.currency) }}</span></span>
                            </Link>
                        </li>
                    </ul>
                </section>

                <section :class="[card, 'divide-y divide-rule']">
                    <Link :href="route('tenant.units.index')" class="block px-6 py-5 transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3">
                        <span :class="label">{{ t('building_show.stats_units') }}</span>
                        <span class="metric-md figure mt-1 block text-[2rem] text-ink">{{ structure.units }}</span>
                    </Link>
                    <div class="px-6 py-5">
                        <span :class="label">{{ t('building_show.stats_parts') }}</span>
                        <span class="metric-md figure mt-1 block text-[2rem] text-ink">{{ structure.ideal_parts_total }}</span>
                    </div>
                </section>
            </div>

            <!-- The biggest overdue debts, below everything else on the screen. -->
            <section v-if="stats.top_debtors?.length" :class="card">
                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-6 py-5">
                    <div>
                        <h2 class="card-title text-ink">{{ t('dashboard.top_debtors') }}</h2>
                        <p class="mt-0.5 text-[0.9375rem] text-muted">{{ t('dashboard.top_debtors_hint') }}</p>
                    </div>
                    <Link v-if="stats.debtors_report" :href="route('tenant.reports.show', { type: 'debtors' })" :class="[link, 'inline-flex min-h-11 items-center']">{{ t('dashboard.top_debtors_all') }}</Link>
                </div>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="d in stats.top_debtors" :key="d.id">
                        <Link :href="route('tenant.units.show', { unit: d.id })" :class="[row, 'flex-col items-start sm:flex-row sm:items-center']">
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold text-ink">{{ d.unit }}</span>
                                <span class="block truncate text-[0.8125rem] text-muted">{{ t('dashboard.top_debtors_since', { count: d.charges, date: fdate(d.since) }) }}<template v-if="d.owners"> · {{ d.owners }}</template></span>
                            </span>
                            <span class="metric-sm figure text-error sm:text-right">{{ money(d.amount, currency) }}</span>
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.dashboard-title { min-width: 0; overflow-wrap: break-word; }
</style>
