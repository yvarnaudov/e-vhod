<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import Panel from '@/Components/Panel.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money, num } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ units: Array, funds: { type: Array, default: () => [] }, campaigns: Array, announcements: Array, assembly: Object, signals: Array, documents: Array, linked: Boolean, elsewhere: { type: Array, default: () => [] } });

// A staff member's own homes in buildings other than the one chosen in the switcher: those they may switch to, and those they may not.
const elsewhereSwitchable = computed(() => props.elsewhere.filter((b) => b.can_switch));
const elsewhereLocked = computed(() => props.elsewhere.filter((b) => !b.can_switch));
const names = (list) => list.map((b) => b.name).join(', ');
const switchTo = (b) => router.post(route('tenant.active-building'), { building_id: b.id, to: 'here' }, { preserveState: false });

const page = usePage();
const user = page.props.auth.user;
const copied = ref('');

// Several units: what is owed across all of them first, then each unit shorter, with its payment details folded.
const owned = computed(() => props.units.filter((u) => u.owner));
const minor = (v) => Math.round(parseFloat(v) * 100);
const totals = computed(() => ({
    currency: owned.value[0]?.currency,
    due: owned.value.reduce((s, u) => s + minor(u.due), 0) / 100,
    overdue: owned.value.reduce((s, u) => s + (u.has_overdue ? minor(u.overdue) : 0), 0) / 100,
}));
const many = computed(() => owned.value.length > 1);

const copy = async (key, text) => {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        // clipboard not available (http / old browser): the text stays selectable
    }
};

// Mobile first: the owner is on a phone. What is owed and how to pay come first; the base styles are the phone layout.
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
// «Плати с ePay»: the server makes the bill and sends the browser on to ePay (a full page visit).
const paying = ref('');
const payOnline = (unit) => router.post(route('tenant.portal.epay.start', { unit: unit.id }), {}, { preserveScroll: true, onStart: () => (paying.value = unit.id), onFinish: () => (paying.value = '') });
const copyButton = 'inline-flex min-h-11 shrink-0 items-center rounded-md px-3 text-sm font-medium text-link transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule';
</script>

<template>
    <Head :title="t('portal.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader><span class="min-w-0"><span class="block text-base font-medium leading-snug tracking-normal text-ink-2">{{ t('portal.welcome') }}</span>{{ user.name }}</span></PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!elsewhere.length && (!linked || !units.length)" class="rounded-lg bg-warn-tint p-4 text-sm text-warn-ink">{{ t('portal.not_linked') }}</p>

            <div v-if="elsewhereSwitchable.length" class="flex items-start gap-3 rounded-lg bg-warn-tint px-5 py-3 text-sm text-warn-ink" role="status">
                <svg class="mt-0.5 size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4l9 16H3zM12 10v4M12 17h.01" /></svg>
                <div class="flex flex-col gap-x-4 sm:flex-row sm:flex-wrap sm:items-center">
                    <span>{{ t(units.length ? 'portal.elsewhere_also' : 'portal.elsewhere_only', { buildings: names(elsewhereSwitchable) }) }}</span>
                    <button v-for="b in elsewhereSwitchable" :key="b.id" type="button" class="inline-flex min-h-11 items-center text-start font-medium underline underline-offset-4 sm:min-h-6" @click="switchTo(b)">{{ t('portal.elsewhere_switch', { building: b.name }) }}</button>
                </div>
            </div>
            <div v-if="elsewhereLocked.length" class="flex items-start gap-3 rounded-lg bg-warn-tint px-5 py-3 text-sm text-warn-ink" role="status">
                <svg class="mt-0.5 size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4l9 16H3zM12 10v4M12 17h.01" /></svg>
                <span>{{ t('portal.elsewhere_no_access', { buildings: names(elsewhereLocked) }) }}</span>
            </div>

            <section v-if="units.length" class="space-y-3">
                <h2 class="home-title text-base font-semibold text-ink">{{ t('portal.my_units') }}</h2>
                <dl v-if="many" class="grid grid-cols-2 gap-x-4 gap-y-1 rounded-lg bg-paper-2 p-4 shadow-panel sm:p-5">
                    <DescriptionItem :label="t('portal.total_due')"><span class="figure text-2xl font-semibold" :class="totals.overdue ? 'text-error' : 'text-ink'">{{ money(totals.due, totals.currency) }}</span></DescriptionItem>
                    <DescriptionItem v-if="totals.overdue" :label="t('portal.overdue')"><span class="figure text-2xl font-semibold text-error">{{ money(totals.overdue, totals.currency) }}</span></DescriptionItem>
                </dl>
                <div class="grid gap-4 md:grid-cols-2">
                    <article v-for="u in units" :key="u.id" class="rounded-lg bg-paper-2 p-4 shadow-panel sm:p-5">
                        <header class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="home-title font-semibold text-ink">{{ u.label }}</h3>
                                <p class="text-sm text-ink-2">{{ u.building }}</p>
                            </div>
                            <div class="flex flex-wrap justify-end gap-1">
                                <StatusChip v-for="k in u.kinds" :key="k">{{ t('portal.' + k) }}</StatusChip>
                            </div>
                        </header>
                        <p v-if="u.share" class="mt-1 text-[0.8125rem] text-muted">{{ t('portal.share', { share: u.share }) }}</p>

                        <template v-if="u.owner">
                            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3">
                                <DescriptionItem :label="t('portal.due')"><span class="figure text-2xl font-semibold" :class="u.has_overdue ? 'text-error' : 'text-ink'">{{ money(u.due, u.currency) }}</span></DescriptionItem>
                                <DescriptionItem v-if="u.has_overdue" :label="t('portal.overdue')"><span class="figure text-2xl font-semibold text-error">{{ money(u.overdue, u.currency) }}</span></DescriptionItem>
                                <DescriptionItem v-if="u.credit !== '0.00'" :label="t('portal.credit')"><span class="figure text-2xl font-semibold text-success-ink">{{ money(u.credit, u.currency) }}</span></DescriptionItem>
                            </dl>
                            <p v-if="u.due === '0.00'" class="mt-2 text-sm text-success-ink">{{ t('portal.all_paid') }}</p>
                            <div v-if="u.epay?.online" class="mt-4">
                                <button type="button" class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-primary px-4 text-sm font-semibold text-on-primary transition-colors duration-(--dur-micro) hover:bg-primary-hover disabled:opacity-60 sm:w-auto" :disabled="paying === u.id" @click="payOnline(u)">
                                    {{ paying === u.id ? t('portal.pay_online_wait') : t('portal.pay_online', { amount: money(u.due, u.currency) }) }}
                                </button>
                                <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('portal.pay_online_hint') }}</p>
                            </div>

                            <details v-if="u.pay || u.epay" class="group mt-4 rounded-md bg-paper-3 px-3 py-1" :open="!many && u.due !== '0.00'">
                                <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 text-sm font-medium text-ink [&::-webkit-details-marker]:hidden">{{ t('portal.pay_title') }}<svg class="size-4 shrink-0 text-ink-2 transition-transform duration-(--dur-micro) group-open:rotate-180" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg></summary>
                                <dl v-if="u.pay" class="space-y-3 pb-3 pt-1">
                                    <DescriptionItem :label="t('portal.pay_holder')"><span class="text-sm text-ink">{{ u.pay.holder }}, {{ u.pay.bank }}</span></DescriptionItem>
                                    <div>
                                        <dt class="text-sm text-ink-2">{{ t('portal.pay_iban') }}</dt>
                                        <dd class="flex items-center justify-between gap-2">
                                            <span class="figure break-words text-sm font-medium text-ink">{{ u.pay.iban }}</span>
                                            <button type="button" :class="copyButton" @click="copy(u.id + 'i', u.pay.iban.replace(/\s/g, ''))">{{ copied === u.id + 'i' ? t('portal.copied') : t('portal.copy') }}</button>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-sm text-ink-2">{{ t('portal.pay_reference') }}</dt>
                                        <dd class="flex items-center justify-between gap-2">
                                            <span class="break-words text-sm font-medium text-ink">{{ u.pay.reference }}</span>
                                            <button type="button" :class="copyButton" @click="copy(u.id + 'r', u.pay.reference)">{{ copied === u.id + 'r' ? t('portal.copied') : t('portal.copy') }}</button>
                                        </dd>
                                    </div>
                                    <p class="text-[0.8125rem] text-ink-2">{{ t('portal.pay_hint') }}</p>
                                </dl>
                                <dl v-if="u.epay" class="space-y-3 pb-3" :class="u.pay ? 'border-t border-rule pt-3' : 'pt-1'">
                                    <p class="text-sm font-medium text-ink">{{ t('portal.pay_epay') }}</p>
                                    <DescriptionItem :label="t('portal.pay_epay_merchant')"><span class="text-sm text-ink">{{ u.epay.merchant }}</span></DescriptionItem>
                                    <div>
                                        <dt class="text-sm text-ink-2">{{ t('portal.pay_epay_number') }}</dt>
                                        <dd class="flex items-center justify-between gap-2">
                                            <span class="figure text-lg font-semibold tracking-wider text-ink">{{ u.epay.number }}</span>
                                            <button type="button" :class="copyButton" @click="copy(u.id + 'e', u.epay.number)">{{ copied === u.id + 'e' ? t('portal.copied') : t('portal.copy') }}</button>
                                        </dd>
                                    </div>
                                    <p class="text-[0.8125rem] text-ink-2">{{ t('portal.pay_epay_hint') }}</p>
                                </dl>
                            </details>

                            <Link :href="route('tenant.portal.unit', { unit: u.id })" class="mt-3 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline">{{ t('portal.details') }}</Link>
                        </template>
                    </article>
                </div>
            </section>

            <section v-if="funds.length" class="space-y-3">
                <h2 class="home-title text-base font-semibold text-ink">{{ t('portal.funds') }}</h2>
                <div class="grid gap-4 md:grid-cols-2">
                    <article v-for="b in funds" :key="b.building" class="rounded-lg bg-paper-2 p-4 shadow-panel sm:p-5">
                        <header class="flex items-baseline justify-between gap-3">
                            <h3 class="home-title min-w-0 font-semibold text-ink">{{ b.building }}</h3>
                            <p class="shrink-0 text-[0.8125rem] text-muted">{{ t('portal.funds_as_of', { date: b.as_of }) }}</p>
                        </header>
                        <ul class="mt-2 divide-y divide-rule text-sm">
                            <li v-for="f in b.funds" :key="f.id" class="flex items-center justify-between gap-3 py-2"><span class="text-ink-2">{{ f.name }}</span><span class="figure font-medium text-ink">{{ money(f.balance, b.currency) }}</span></li>
                        </ul>
                        <p class="mt-1 flex items-center justify-between gap-3 border-t border-rule pt-3"><span class="text-sm font-medium text-ink">{{ t('portal.funds_total') }}</span><span class="figure text-2xl font-semibold text-ink">{{ money(b.total, b.currency) }}</span></p>
                    </article>
                </div>
            </section>

            <section v-if="assembly" class="rounded-lg border-s-4 border-accent bg-paper-2 p-4 text-ink shadow-panel sm:p-5">
                <h2 class="home-title flex flex-wrap items-center gap-2 text-sm font-semibold">{{ t('portal.assembly') }}<StatusChip v-if="assembly.live" tone="warn">{{ t('portal_assembly.live') }}</StatusChip></h2>
                <p class="mt-0.5 text-sm">{{ assembly.building }}</p>
                <p class="mt-2">{{ assembly.type_label }}, <span class="figure">{{ assembly.at }}</span><span v-if="assembly.location">, {{ assembly.location }}</span></p>
                <p v-if="assembly.has_video" class="mt-1 text-sm text-ink-2">{{ t('portal_assembly.has_video') }}</p>
                <details v-if="assembly.items.length" class="mt-1 text-sm">
                    <summary class="flex min-h-11 cursor-pointer items-center font-medium">{{ t('portal.agenda') }}</summary>
                    <ol class="list-decimal pb-1 ps-5"><li v-for="(item, i) in assembly.items" :key="i">{{ item }}</li></ol>
                </details>
                <div v-if="assembly.href" class="mt-3"><PrimaryLink :href="assembly.href" class="w-full sm:w-auto">{{ assembly.live ? t('portal_assembly.join') : t('portal_assembly.open') }}</PrimaryLink></div>
            </section>

            <section v-if="campaigns.length" class="space-y-3">
                <h2 class="home-title text-base font-semibold text-ink">{{ t('portal.campaigns') }}</h2>
                <article v-for="c in campaigns" :key="c.id" class="rounded-lg bg-paper-2 p-4 shadow-panel sm:p-5">
                    <h3 class="home-title font-semibold text-ink">{{ c.name }}</h3>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-sm text-ink-2"><span>{{ c.building }}</span><span>{{ t('portal.campaign_due', { date: c.due_date }) }}</span></p>
                    <p v-if="c.description" class="mt-2 whitespace-pre-line text-sm text-ink-2">{{ c.description }}</p>
                    <ul class="mt-3 divide-y divide-rule text-sm">
                        <li v-for="m in c.mine" :key="m.unit" class="flex items-center justify-between gap-3 py-2">
                            <span class="text-ink">{{ m.unit }}</span>
                            <span class="flex flex-wrap items-center justify-end gap-x-2">
                                <span class="figure font-medium">{{ money(m.amount, units[0]?.currency) }}</span>
                                <StatusChip :tone="m.status === 'paid' ? 'success' : 'warn'">{{ m.status === 'paid' ? m.status_label : t('portal.campaign_left', { amount: money(m.outstanding, units[0]?.currency) }) }}</StatusChip>
                            </span>
                        </li>
                    </ul>
                    <div class="mt-3">
                        <div class="h-2 overflow-hidden rounded-full bg-paper-3" aria-hidden="true"><div class="h-full origin-left rounded-full bg-success-ink" :style="{ transform: `scaleX(${Math.min(100, c.progress.percent) / 100})` }"></div></div>
                        <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('portal.campaign_progress', { percent: num(c.progress.percent) }) }}</p>
                    </div>
                </article>
            </section>

            <div class="grid gap-4 sm:gap-6 md:grid-cols-2">
                <Panel :title="t('portal.announcements')">
                    <template #actions><SecondaryLink :href="route('tenant.portal.announcements.index')">{{ t('portal.all_announcements') }}</SecondaryLink></template>
                    <p v-if="!announcements.length" class="text-sm text-ink-2">{{ t('portal.no_announcements') }}</p>
                    <ul class="-my-2 divide-y divide-rule">
                        <li v-for="a in announcements" :key="a.id" class="py-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <Link :href="route('tenant.portal.announcements.show', { announcement: a.id })" :class="['font-medium text-ink', link]">{{ a.title }}</Link>
                                <StatusChip v-if="a.pinned" tone="accent">{{ t('portal.pinned') }}</StatusChip>
                            </div>
                            <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span class="figure">{{ a.at }}</span><span v-if="a.building">{{ a.building }}</span></p>
                            <p class="mt-1 text-sm text-ink-2">{{ a.excerpt }}</p>
                        </li>
                    </ul>
                </Panel>

                <Panel :title="t('portal.signals')">
                    <template #actions><SecondaryLink :href="route('tenant.portal.signals.create')">{{ t('portal.new_signal') }}</SecondaryLink></template>
                    <p v-if="!signals.length" class="text-sm text-ink-2">{{ t('portal.no_signals') }}</p>
                    <ul class="-my-2 divide-y divide-rule">
                        <li v-for="s in signals" :key="s.id" class="flex items-center justify-between gap-3 py-3">
                            <Link :href="route('tenant.portal.signals.show', { signal: s.id })" :class="['min-w-0 text-ink', link]">{{ s.title }}</Link>
                            <StatusChip :tone="s.open ? 'warn' : 'success'">{{ s.status_label }}</StatusChip>
                        </li>
                    </ul>
                </Panel>
            </div>

            <Panel :title="t('portal.documents')">
                <template #actions><SecondaryLink :href="route('tenant.portal.documents.index')">{{ t('portal.all_documents') }}</SecondaryLink></template>
                <p v-if="!documents.length" class="text-sm text-ink-2">{{ t('portal.no_documents') }}</p>
                <ul class="-my-2 divide-y divide-rule">
                    <li v-for="d in documents" :key="d.id" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-3 text-sm">
                        <span class="min-w-0"><span class="block text-ink">{{ d.name }}</span><span class="text-[0.8125rem] text-muted">{{ d.category_label }}</span></span>
                        <a :href="route('tenant.portal.documents.download', { document: d.id })" class="inline-flex min-h-11 items-center rounded-md px-3 font-medium text-link hover:bg-paper-3 sm:min-h-9">{{ t('portal.download') }}</a>
                    </li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.home-title { min-width: 0; overflow-wrap: break-word; }
</style>
