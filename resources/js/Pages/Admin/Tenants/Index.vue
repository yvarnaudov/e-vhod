<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ tenants: Object, filters: Object });

const q = ref(props.filters.q ?? '');
const search = () => router.get(route('admin.tenants.index'), q.value ? { q: q.value } : {}, { preserveState: true });

const tone = (status) => ({ active: 'success', trial: 'warn', suspended: 'error' })[status] ?? 'neutral';
const open = (tn) => route('admin.tenants.show', { tenant: tn.id });
</script>

<template>
    <Head :title="t('admin.tenants')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('admin.tenants') }}<template #actions><Link :href="route('admin.settings.edit')" class="text-sm font-medium text-link hover:underline">{{ t('admin.settings') }}</Link></template></PageHeader></template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form class="flex flex-col gap-2 sm:flex-row" role="search" @submit.prevent="search">
                <TextInput v-model="q" type="search" class="block w-full sm:max-w-sm" :placeholder="t('admin.search')" :aria-label="t('admin.search')" />
                <PrimaryButton>{{ t('admin.search_submit') }}</PrimaryButton>
            </form>

            <p v-if="!tenants.data.length" class="text-ink-2">{{ t('common.empty') }}</p>

            <template v-else>
                <!-- Phone: one card per organization. -->
                <ul class="space-y-3 md:hidden">
                    <li v-for="tn in tenants.data" :key="tn.id" class="rounded-lg bg-paper-2 p-4 shadow-panel">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <p class="min-w-0 break-words font-medium text-ink">{{ tn.name }}</p>
                            <StatusChip :tone="tone(tn.status)">{{ tn.status_label }}</StatusChip>
                        </div>
                        <p class="break-all text-sm text-ink-2">/t/{{ tn.slug }}</p>
                        <dl class="mt-3 grid grid-cols-3 gap-3 text-sm">
                            <div><dt class="text-ink-2">{{ t('admin.buildings') }}</dt><dd class="figure font-medium text-ink">{{ tn.buildings }}</dd></div>
                            <div><dt class="text-ink-2">{{ t('admin.members') }}</dt><dd class="figure font-medium text-ink">{{ tn.members }}</dd></div>
                            <div><dt class="text-ink-2">{{ t('admin.created') }}</dt><dd class="figure text-ink">{{ fdate(tn.created_at) }}</dd></div>
                        </dl>
                        <div class="-ms-3 mt-1"><Link :href="open(tn)" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-link hover:bg-paper-3">{{ t('admin.open') }}</Link></div>
                    </li>
                </ul>

                <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                    <table class="min-w-full text-sm">
                        <thead class="bg-paper-3 text-left text-ink-2">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-medium">{{ t('admin.name') }}</th>
                                <th scope="col" class="px-4 py-3 font-medium">{{ t('admin.slug') }}</th>
                                <th scope="col" class="px-4 py-3 font-medium">{{ t('admin.status') }}</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('admin.buildings') }}</th>
                                <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('admin.members') }}</th>
                                <th scope="col" class="px-4 py-3 font-medium">{{ t('admin.created') }}</th>
                                <th scope="col" class="px-4 py-3"><span class="sr-only">{{ t('common.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule">
                            <tr v-for="tn in tenants.data" :key="tn.id">
                                <td class="px-4 py-2.5 font-medium text-ink">{{ tn.name }}</td>
                                <td class="px-4 py-2.5 text-ink-2">{{ tn.slug }}</td>
                                <td class="px-4 py-2.5"><StatusChip :tone="tone(tn.status)">{{ tn.status_label }}</StatusChip></td>
                                <td class="figure px-4 py-2.5 text-right text-ink">{{ tn.buildings }}</td>
                                <td class="figure px-4 py-2.5 text-right text-ink">{{ tn.members }}</td>
                                <td class="figure px-4 py-2.5 text-ink-2">{{ fdate(tn.created_at) }}</td>
                                <td class="px-2 py-1 text-right"><Link :href="open(tn)" class="inline-flex min-h-9 items-center rounded-md px-3 text-sm font-medium text-link hover:bg-paper-3">{{ t('admin.open') }}</Link></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <Pager :paginator="tenants" />
        </div>
    </AuthenticatedLayout>
</template>
