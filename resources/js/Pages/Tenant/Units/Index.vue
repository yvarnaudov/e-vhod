<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Pager from '@/Components/Pager.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { num } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ units: Object, filters: Object, types: Array });

const canManage = usePage().props.auth.can.includes('units.manage');
const filter = reactive({ type: props.filters.type ?? '', q: props.filters.q ?? '' });

const hasFloor = (unit) => unit.floor !== null && unit.floor !== undefined;

const apply = () => router.get(route('tenant.units.index'), Object.fromEntries(Object.entries(filter).filter(([, v]) => v)), { preserveState: true });

// Mobile first: the base styles are the phone layout, `sm:` and `md:` widen it.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('units.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('units.title') }}
                <template v-if="canManage" #actions>
                    <SecondaryLink :href="route('tenant.units.import')">{{ t('import.button') }}</SecondaryLink>
                    <PrimaryLink :href="route('tenant.units.create')">{{ t('units.add') }}</PrimaryLink>
                </template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form class="grid grid-cols-1 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap" @submit.prevent="apply">
                <input v-model="filter.q" type="search" :placeholder="t('units.search')" :aria-label="t('units.search')" :class="[field, 'sm:col-span-3 lg:w-64']" />
                <SelectInput v-model="filter.type" :aria-label="t('units.type')" class="lg:!w-auto" @change="apply">
                    <option value="">{{ t('units.all_types') }}</option>
                    <option v-for="ty in types" :key="ty.id" :value="ty.id">{{ ty.name }}</option>
                </SelectInput>
            </form>

            <!-- Phone: one card per unit. -->
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!units.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="unit in units.data" :key="unit.id" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.units.show', { unit: unit.id })" :class="['min-h-6 font-medium text-ink', link]">{{ unit.type?.name }} {{ unit.number }}</Link>
                        <span v-if="num(unit.area)" class="shrink-0 text-sm text-ink-2"><span class="figure">{{ num(unit.area) }}</span> {{ t('units.sqm') }}</span>
                    </div>
                    <p v-if="unit.entrance || hasFloor(unit)" class="mt-0.5 text-sm text-ink-2">
                        <template v-if="unit.entrance">{{ t('units.entrance') }} {{ unit.entrance.name }}</template><template v-if="unit.entrance && hasFloor(unit)"> · </template><template v-if="hasFloor(unit)">{{ t('units.floor') }} <span class="figure">{{ unit.floor }}</span></template>
                    </p>
                    <p class="mt-1 text-sm text-ink-2">{{ t('units.ideal_parts') }} <span class="figure text-ink">{{ num(unit.ideal_parts) }}</span></p>
                </li>
            </ul>

            <!-- From md: the table. -->
            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('units.entrance') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('units.floor') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('units.unit') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('units.area') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('units.ideal_parts') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!units.data.length"><td colspan="5" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="unit in units.data" :key="unit.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="px-4 py-2.5 text-ink-2">{{ unit.entrance?.name ?? '—' }}</td>
                            <td class="figure px-4 py-2.5 text-ink-2">{{ hasFloor(unit) ? unit.floor : '—' }}</td>
                            <td class="px-4 py-2.5 font-medium"><Link :href="route('tenant.units.show', { unit: unit.id })" :class="['text-ink', link]">{{ unit.type?.name }} {{ unit.number }}</Link></td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right text-ink">{{ num(unit.area) }}</td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right text-ink">{{ num(unit.ideal_parts) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="units" />
        </div>
    </AuthenticatedLayout>
</template>
