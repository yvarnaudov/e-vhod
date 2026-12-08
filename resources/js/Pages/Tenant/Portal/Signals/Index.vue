<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ signals: Object, scope: { type: String, default: 'building' }, q: { type: String, default: '' } });

// Searching keeps the view (building / mine); switching the view keeps the search.
const term = ref(props.q);
const params = (scope) => ({ ...(scope === 'mine' ? { scope: 'mine' } : {}), ...(term.value.trim() ? { q: term.value.trim() } : {}) });
const search = () => router.get(route('tenant.portal.signals.index'), params(props.scope), { preserveState: true, preserveScroll: true, replace: true });

// Two views of one list: everything in the user's buildings (to see what is already reported) and only their own.
const views = [
    { key: 'building', label: t('portal.signals_building') },
    { key: 'mine', label: t('portal.signals_mine') },
];
</script>

<template>
    <Head :title="t('portal.signals_title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('portal.signals_title') }}
                <template #actions><PrimaryLink :href="route('tenant.portal.signals.create')">{{ t('portal.new_signal') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-3 px-4 py-6 sm:space-y-4 sm:px-6 sm:py-8 lg:px-8">
            <nav :aria-label="t('portal.signals_title')" class="flex gap-1 border-b border-rule">
                <Link
                    v-for="v in views"
                    :key="v.key"
                    :href="route('tenant.portal.signals.index', params(v.key))"
                    :aria-current="scope === v.key ? 'page' : undefined"
                    preserve-scroll
                    class="-mb-px inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-medium whitespace-nowrap transition-colors duration-(--dur-micro)"
                    :class="scope === v.key ? 'border-accent text-ink' : 'border-transparent text-ink-2 hover:text-ink'"
                >{{ v.label }}</Link>
            </nav>
            <p v-if="scope === 'building'" class="text-sm text-ink-2">{{ t('portal.signals_building_hint') }}</p>

            <form role="search" class="relative sm:max-w-md" @submit.prevent="search">
                <svg class="pointer-events-none absolute start-3.5 top-1/2 size-5 -translate-y-1/2 text-ink-2" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="9" r="5.5" /><path d="M13.5 13.5L17 17" /></svg>
                <input v-model="term" type="search" :placeholder="t('portal.signals_search')" :aria-label="t('portal.signals_search')" class="h-11 w-full rounded-md border-control bg-paper-2 ps-10 text-sm text-ink placeholder:text-muted" @search="search" />
            </form>

            <p v-if="!signals.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ q ? t('portal.no_signals_found') : scope === 'mine' ? t('portal.no_signals') : t('portal.no_signals_building') }}</p>
            <Link v-for="s in signals.data" :key="s.id" :href="route('tenant.portal.signals.show', { signal: s.id })" class="flex items-start justify-between gap-3 rounded-lg bg-paper-2 p-4 shadow-panel transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:p-5">
                <div class="min-w-0">
                    <p class="item-title font-medium text-ink">{{ s.title }}</p>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span v-if="s.mine && scope === 'building'" class="font-medium text-accent">{{ t('portal.signal_yours') }}</span><span>{{ s.building }}</span><span>{{ s.category_label }}</span><span class="figure">{{ s.at }}</span></p>
                </div>
                <StatusChip :tone="s.open ? 'warn' : 'success'">{{ s.status_label }}</StatusChip>
            </Link>
            <Pager :paginator="signals" />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.item-title { min-width: 0; overflow-wrap: break-word; }
</style>
