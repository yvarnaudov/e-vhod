<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ q: String, too_short: Boolean, results: Object });

const term = ref(props.q);
const submit = () => router.get(route('tenant.search'), { q: term.value }, { preserveState: true });
const total = computed(() => props.results.units.length + props.results.persons.length + props.results.documents.length);

const link = 'font-medium text-link hover:underline';
</script>

<template>
    <Head :title="t('search.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('search.title') }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form class="flex flex-col gap-3 sm:flex-row" role="search" @submit.prevent="submit">
                <input v-model="term" type="search" autofocus :placeholder="t('search.placeholder')" :aria-label="t('search.placeholder')" class="h-11 grow rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10" />
                <PrimaryButton>{{ t('search.go') }}</PrimaryButton>
            </form>

            <p v-if="too_short" class="text-sm text-ink-2">{{ t('search.too_short') }}</p>
            <p v-else-if="q && !total" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('search.nothing', { q }) }}</p>

            <Panel v-if="results.units.length" :title="t('search.units')">
                <ul class="-my-2 divide-y divide-rule text-sm">
                    <li v-for="u in results.units" :key="u.id" class="py-3">
                        <Link :href="route('tenant.units.show', { unit: u.id })" :class="link">{{ u.label }}</Link>
                        <span class="ms-2 text-ink-2">{{ u.building }}</span>
                        <span v-if="u.name" class="ms-2 text-ink-2">{{ u.name }}</span>
                    </li>
                </ul>
            </Panel>

            <Panel v-if="results.persons.length" :title="t('search.persons')">
                <ul class="-my-2 divide-y divide-rule text-sm">
                    <li v-for="p in results.persons" :key="p.id" class="py-3">
                        <Link :href="route('tenant.persons.edit', { person: p.id })" :class="link">{{ p.name }}</Link>
                        <span class="ms-2 break-all text-ink-2">{{ [p.email, p.phone].filter(Boolean).join(', ') }}</span>
                        <div v-if="p.units.length" class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[0.8125rem]">
                            <Link v-for="u in p.units" :key="u.id" :href="route('tenant.units.show', { unit: u.id })" class="text-ink-2 hover:text-link hover:underline">{{ u.label }}</Link>
                        </div>
                    </li>
                </ul>
            </Panel>

            <Panel v-if="results.documents.length" :title="t('search.documents')">
                <ul class="-my-2 divide-y divide-rule text-sm">
                    <li v-for="d in results.documents" :key="d.id" class="py-3">
                        <a :href="route('tenant.documents.download', { document: d.id })" class="break-words font-medium text-link hover:underline">{{ d.name }}</a>
                        <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span>{{ d.file }}</span><span v-if="d.building">{{ d.building }}</span><span class="figure">{{ d.size }}</span></p>
                    </li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
