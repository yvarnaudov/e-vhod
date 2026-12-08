<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FilterPanel from '@/Components/FilterPanel.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ signals: Object, filters: Object, categories: Array, priorities: Array, statuses: Array, can: Object });

const f = reactive({ status: 'open', category: '', priority: '', q: '', mine: '', ...props.filters });
const apply = () => router.get(route('tenant.signals.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });

// Mobile first: the base styles are the phone layout, `sm:` and `md:` widen it.
const priorityTone = { urgent: 'error', high: 'warn', normal: 'neutral', low: 'muted' };
const statusTone = { new: 'accent', acknowledged: 'neutral', in_progress: 'warn', resolved: 'success', rejected: 'muted' };
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('signals.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('signals.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.signals.create')">{{ t('signals.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <FilterPanel :active="[f.status !== 'open', f.category, f.priority, f.mine].filter(Boolean).length" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <template #search><input v-model="f.q" type="search" :placeholder="t('signals.search')" :aria-label="t('signals.search')" :class="[field, 'min-w-0 flex-1 sm:col-span-3 lg:w-56 lg:flex-none']" /></template>
                <SelectInput v-model="f.status" :aria-label="t('signals.status')" class="col-span-2 sm:col-span-1 lg:!w-auto" @change="apply"><option value="open">{{ t('signals.open') }}</option><option value="all">{{ t('signals.all') }}</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option></SelectInput>
                <SelectInput v-model="f.category" :aria-label="t('signals.category')" class="col-span-2 sm:col-span-1 lg:!w-auto" @change="apply"><option value="">{{ t('signals.category') }}: {{ t('signals.all') }}</option><option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option></SelectInput>
                <SelectInput v-model="f.priority" :aria-label="t('signals.priority')" class="col-span-2 sm:col-span-1 lg:!w-auto" @change="apply"><option value="">{{ t('signals.priority') }}: {{ t('signals.all') }}</option><option v-for="p in priorities" :key="p.value" :value="p.value">{{ p.label }}</option></SelectInput>
                <label class="col-span-2 flex min-h-11 items-center gap-3 text-sm text-ink sm:col-span-1"><input v-model="f.mine" type="checkbox" true-value="1" false-value="" class="size-5 rounded" @change="apply" />{{ t('signals.mine') }}</label>
            </FilterPanel>

            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel xl:hidden">
                <li v-if="!signals.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="s in signals.data" :key="s.id" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.signals.show', { signal: s.id })" :class="['sig-title min-h-6 font-medium text-ink', link]">{{ s.title }}</Link>
                        <StatusChip :tone="priorityTone[s.priority] ?? 'neutral'">{{ s.priority_label }}</StatusChip>
                    </div>
                    <p v-if="s.unit" class="text-sm text-ink-2">{{ s.unit }}</p>
                    <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-2">
                        <StatusChip :tone="statusTone[s.status] ?? 'neutral'">{{ s.status_label }}</StatusChip>
                        <span>{{ s.category_label }}</span>
                        <span class="figure">{{ fdate(s.created_at) }}</span>
                    </p>
                    <p v-if="s.assignee" class="mt-0.5 text-[0.8125rem] text-muted">{{ t('signals.assignee') }} {{ s.assignee }}</p>
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel xl:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2"><tr>
                        <th scope="col" class="px-4 py-3 font-medium">{{ t('signals.priority') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('signals.heading') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('signals.category') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ t('signals.status') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('signals.assignee') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('signals.created') }}</th>
                    </tr></thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!signals.data.length"><td colspan="6" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="s in signals.data" :key="s.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="px-4 py-2.5"><StatusChip :tone="priorityTone[s.priority] ?? 'neutral'">{{ s.priority_label }}</StatusChip></td>
                            <td class="px-4 py-2.5"><Link :href="route('tenant.signals.show', { signal: s.id })" :class="['sig-title font-medium text-ink', link]">{{ s.title }}</Link><p v-if="s.unit" class="text-[0.8125rem] text-muted">{{ s.unit }}</p></td>
                            <td class="px-4 py-2.5 text-ink-2">{{ s.category_label }}</td>
                            <td class="px-4 py-2.5"><StatusChip :tone="statusTone[s.status] ?? 'neutral'">{{ s.status_label }}</StatusChip></td>
                            <td class="px-4 py-2.5 text-ink-2">{{ s.assignee }}</td><td class="figure whitespace-nowrap px-4 py-2.5 text-ink-2">{{ fdate(s.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="signals" />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.sig-title { min-width: 0; overflow-wrap: break-word; }
</style>
