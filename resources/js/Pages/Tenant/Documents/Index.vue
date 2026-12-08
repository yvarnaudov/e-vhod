<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import FilterPanel from '@/Components/FilterPanel.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ documents: Object, filters: Object, buildings: Array, categories: Array, used: Number, can: Object });

const f = reactive({ building: '', category: '', q: '', scope: '', ...props.filters });
const apply = () => router.get(route('tenant.documents.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });
const usedLabel = props.used >= 1048576 ? `${(props.used / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(props.used / 1024))} KB`;

const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const dl = 'break-words font-medium text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('documents.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('documents.title') }}
                <template #meta><span>{{ t('documents.used', { size: usedLabel }) }}</span></template>
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.documents.create')">{{ t('documents.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <FilterPanel :active="[f.building, f.category, f.scope].filter(Boolean).length" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <template #search><input v-model="f.q" type="search" :placeholder="t('documents.search')" :aria-label="t('documents.search')" :class="[field, 'min-w-0 flex-1 sm:col-span-3 lg:w-56 lg:flex-none']" /></template>
                <SelectInput v-if="buildings.length > 1" v-model="f.building" :aria-label="t('documents.building')" class="col-span-2 sm:col-span-1 lg:!w-auto" @change="apply"><option value="">{{ t('documents.building') }}: {{ t('documents.all') }}</option><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></SelectInput>
                <SelectInput v-model="f.category" :aria-label="t('documents.category')" class="col-span-2 sm:col-span-1 lg:!w-auto" @change="apply"><option value="">{{ t('documents.category') }}: {{ t('documents.all') }}</option><option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option></SelectInput>
                <SelectInput v-model="f.scope" :aria-label="t('documents.all')" class="lg:!w-auto" @change="apply"><option value="">{{ t('documents.all') }}</option><option value="library">{{ t('documents.library_only') }}</option></SelectInput>
            </FilterPanel>

            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!documents.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="d in documents.data" :key="d.id" class="px-4 py-3">
                    <a :href="route('tenant.documents.download', { document: d.id })" :class="dl">{{ d.name }}</a>
                    <p class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-[0.8125rem] text-muted"><span>{{ d.category_label }}</span><span v-if="d.building">{{ d.building }}</span><span>{{ d.visibility_label }}</span><span class="figure">{{ d.size }}</span><span class="figure">{{ fdate(d.created_at) }}</span><span v-if="d.uploaded_by">{{ d.uploaded_by }}</span></p>
                    <div v-if="can.manage" class="-ms-3 mt-1 flex">
                        <Link :href="route('tenant.documents.edit', { document: d.id })" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-ink hover:bg-paper-3">{{ t('common.edit') }}</Link>
                    </div>
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2"><tr>
                        <th scope="col" class="px-4 py-3 font-medium">{{ t('documents.name') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('documents.category') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('documents.building') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ t('documents.visibility') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('documents.size') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('documents.uploaded') }}</th><th v-if="can.manage" scope="col" class="px-4 py-3"><span class="sr-only">{{ t('common.actions') }}</span></th>
                    </tr></thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!documents.data.length"><td colspan="7" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="d in documents.data" :key="d.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="px-4 py-2.5"><a :href="route('tenant.documents.download', { document: d.id })" :class="dl">{{ d.name }}</a></td>
                            <td class="px-4 py-2.5 text-ink-2">{{ d.category_label }}</td><td class="px-4 py-2.5 text-ink-2">{{ d.building }}</td>
                            <td class="px-4 py-2.5 text-ink-2">{{ d.visibility_label }}</td><td class="figure whitespace-nowrap px-4 py-2.5 text-ink-2">{{ d.size }}</td>
                            <td class="px-4 py-2.5 text-ink-2"><span class="figure">{{ fdate(d.created_at) }}</span><span v-if="d.uploaded_by" class="ms-2 text-muted">{{ d.uploaded_by }}</span></td>
                            <td v-if="can.manage" class="whitespace-nowrap px-2 py-1 text-right">
                                <Link :href="route('tenant.documents.edit', { document: d.id })" class="inline-flex min-h-9 items-center rounded-md px-3 text-sm font-medium text-ink hover:bg-paper-3">{{ t('common.edit') }}</Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="documents" />
        </div>
    </AuthenticatedLayout>
</template>
