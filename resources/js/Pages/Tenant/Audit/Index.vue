<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import FilterPanel from '@/Components/FilterPanel.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ entries: Object, filters: Object, types: Array, actions: Array, users: Array });

const f = reactive({ type: '', action: '', user: '', from: '', to: '', q: '', record: '', ...props.filters });
const open = ref({});

const apply = () => router.get(route('tenant.audit.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });
const reset = () => router.get(route('tenant.audit.index'));
const tone = { created: 'success', updated: 'accent', deleted: 'error' };

const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
</script>

<template>
    <Head :title="t('audit.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('audit.title') }}<template #meta><span>{{ t('audit.intro') }}</span></template></PageHeader></template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 lg:px-8">
            <FilterPanel :active="[f.type, f.user, f.from, f.to, f.action, f.record].filter(Boolean).length" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <template #search><input v-model="f.q" type="search" :placeholder="t('audit.search')" :aria-label="t('audit.search')" :class="[field, 'min-w-0 flex-1 sm:col-span-3 lg:w-64 lg:flex-none']" /></template>
                <SelectInput v-model="f.type" :aria-label="t('audit.type')" class="col-span-2 sm:col-span-1 lg:w-auto" @change="apply"><option value="">{{ t('audit.type') }}: {{ t('audit.all') }}</option><option v-for="x in types" :key="x.value" :value="x.value">{{ x.label }}</option></SelectInput>
                <SelectInput v-model="f.user" :aria-label="t('audit.user')" class="col-span-2 sm:col-span-1 lg:w-auto" @change="apply"><option value="">{{ t('audit.user') }}: {{ t('audit.all') }}</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></SelectInput>
                <div><label for="audit-from" class="mb-1 block text-sm text-ink-2">{{ t('audit.from') }}</label><DateInput id="audit-from" v-model="f.from" :class="[field, 'lg:w-auto']" @change="apply" /></div>
                <div><label for="audit-to" class="mb-1 block text-sm text-ink-2">{{ t('audit.to') }}</label><DateInput id="audit-to" v-model="f.to" :class="[field, 'lg:w-auto']" @change="apply" /></div>
                <SecondaryButton v-if="[f.type, f.user, f.from, f.to, f.q, f.action, f.record].some(Boolean)" type="button" class="col-span-2 sm:col-span-1" @click="reset">{{ t('audit.reset') }}</SecondaryButton>
            </FilterPanel>

            <p v-if="!entries.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('audit.empty') }}</p>

            <ul v-else class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <li v-for="e in entries.data" :key="e.id" class="px-4 py-3 sm:px-6">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <StatusChip :tone="tone[e.action] ?? 'neutral'">{{ e.action_label }}</StatusChip>
                        <span class="text-ink"><span class="text-ink-2">{{ e.type_label }}</span> {{ e.label }}</span>
                        <Link v-if="e.record" :href="route('tenant.audit.index', { record: e.record })" class="text-[0.8125rem] font-medium text-link hover:underline">{{ t('audit.history') }}</Link>
                    </div>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span class="figure">{{ e.at }}</span><span>{{ e.user }}</span></p>
                    <template v-if="e.changes.length">
                        <RowAction class="-ms-3" @click="open[e.id] = !open[e.id]">{{ open[e.id] ? t('audit.hide') : t('audit.show') }} ({{ e.changes.length }})</RowAction>
                        <dl v-if="open[e.id]" class="mt-1 grid gap-x-4 gap-y-1 rounded-md bg-paper-3 p-3 text-[0.8125rem] sm:grid-cols-[max-content_1fr]">
                            <template v-for="c in e.changes" :key="c.field">
                                <dt class="text-ink-2">{{ c.field }}</dt>
                                <dd class="break-words"><span v-if="c.old !== null" class="text-error line-through">{{ c.old }}</span><svg v-if="c.old !== null && c.new !== null" class="mx-1.5 inline size-3.5 text-muted" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5" /></svg><span v-if="c.new !== null" class="text-success-ink">{{ c.new }}</span></dd>
                            </template>
                        </dl>
                    </template>
                </li>
            </ul>

            <Pager :paginator="entries" />
        </div>
    </AuthenticatedLayout>
</template>
