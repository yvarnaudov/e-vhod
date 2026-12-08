<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ assemblies: Object, filters: Object, statuses: Array, can: Object });

const f = reactive({ status: '', ...props.filters });
const apply = () => router.get(route('tenant.assemblies.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });

const tone = { draft: 'muted', invited: 'accent', held: 'warn', closed: 'success', cancelled: 'error' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('assemblies.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('assemblies.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.assemblies.create')">{{ t('assemblies.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:flex" @submit.prevent="apply">
                <SelectInput v-model="f.status" :aria-label="t('assemblies.status')" class="lg:!w-auto" @change="apply"><option value="">{{ t('assemblies.status') }}: {{ t('assemblies.all') }}</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option></SelectInput>
            </form>

            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!assemblies.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="a in assemblies.data" :key="a.id" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.assemblies.show', { assembly: a.id })" :class="['figure min-h-6 font-medium text-ink', link]">{{ fdate(a.scheduled_at) }}</Link>
                        <StatusChip :tone="tone[a.status] ?? 'neutral'">{{ a.status_label }}</StatusChip>
                    </div>
                    <p class="mt-0.5 text-sm text-ink">{{ a.type_label }}<template v-if="a.is_repeat"> ({{ t('assemblies.repeat') }})</template></p>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-sm text-ink-2"><span>{{ a.location }}</span><span v-if="a.quorum_pct !== null" class="figure font-medium" :class="a.quorum_reached ? 'text-success-ink' : 'text-error'">{{ t('assemblies.quorum') }} {{ a.quorum_pct }} %</span></p>
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2"><tr>
                        <th scope="col" class="px-4 py-3 font-medium">{{ t('assemblies.when') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('assemblies.type') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ t('assemblies.where') }}</th><th scope="col" class="px-4 py-3 font-medium">{{ t('assemblies.status') }}</th><th scope="col" class="px-4 py-3 text-right font-medium">{{ t('assemblies.quorum') }}</th>
                    </tr></thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!assemblies.data.length"><td colspan="5" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="a in assemblies.data" :key="a.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="figure whitespace-nowrap px-4 py-2.5"><Link :href="route('tenant.assemblies.show', { assembly: a.id })" :class="['font-medium text-ink', link]">{{ fdate(a.scheduled_at) }}</Link></td>
                            
                            <td class="px-4 py-2.5 text-ink-2">{{ a.type_label }}<span v-if="a.is_repeat" class="ms-1 text-[0.8125rem] text-muted">({{ t('assemblies.repeat') }})</span></td>
                            <td class="px-4 py-2.5 text-ink-2">{{ a.location }}</td>
                            <td class="px-4 py-2.5"><StatusChip :tone="tone[a.status] ?? 'neutral'">{{ a.status_label }}</StatusChip></td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right"><span v-if="a.quorum_pct !== null" class="font-medium" :class="a.quorum_reached ? 'text-success-ink' : 'text-error'">{{ a.quorum_pct }} %</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="assemblies" />
        </div>
    </AuthenticatedLayout>
</template>
